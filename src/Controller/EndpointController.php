<?php

declare(strict_types=1);

namespace Clesson\MCP\Controller;

use Clesson\MCP\Constant\Configuration;
use Clesson\MCP\Exception\RateLimitException;
use Clesson\MCP\Helper\HttpBridge;
use Clesson\MCP\Service\ServerConfiguration;
use Clesson\MCP\Service\AuditWriter;
use Clesson\MCP\Service\OAuthServer;
use Clesson\MCP\Service\TransportException;
use Clesson\MCP\Service\TransportGuard;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\HTTPResponse_Exception;
use SilverStripe\Forms\Form;
use SilverStripe\Security\Security;
use SilverStripe\Security\SecurityToken;
use SilverStripe\Core\Injector\Injector;
use Throwable;

/**
 * Common fail-closed HTTP boundary; subclasses implement distinct access policies.
 *
 * @package Clesson\MCP
 * @subpackage Controllers
 */
class EndpointController extends Controller
{
    /** Disabling the server also closes native Form actions, not only index handlers. */
    protected function init(): void
    {
        parent::init();
        $this->secureResponse($this->getResponse());
        if (ServerConfiguration::config()->get(Configuration::ENABLED) !== true) {
            $this->httpError(404);
        }
    }

    /** Never activates a configured route before administrator opt-in. */
    protected function boundary(callable $operation): HTTPResponse
    {
        if (ServerConfiguration::config()->get(Configuration::ENABLED) !== true) {
            return new HTTPResponse('MCP is disabled.', 404);
        }
        try {
            return $this->secureResponse($operation());
        } catch (HTTPResponse_Exception $exception) {
            return $this->secureResponse($exception->getResponse());
        } catch (Throwable $exception) {
            return $this->secureResponse($this->rejection($exception));
        }
    }

    /** Native Form routes use the same controlled errors without changing their return contract. */
    protected function formBoundary(callable $operation): Form
    {
        try {
            return $operation();
        } catch (HTTPResponse_Exception $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new HTTPResponse_Exception($this->secureResponse($this->rejection($exception)));
        }
    }

    /** Audits invalid submissions before native Form validation can reject them outside the handler. */
    protected function checkFormSubmission(string $operation): void
    {
        $request = $this->getRequest();
        if ($request->httpMethod() !== 'POST' || (new SecurityToken())->checkRequest($request)) {
            return;
        }
        (new AuditWriter())->write($operation, 'denied', ['member' => Security::getCurrentUser()?->ID]);
        throw new TransportException('A valid session-bound CSRF token is required.', 403);
    }

    /** Handles protocol denials explicitly while keeping unexpected diagnostics off the wire. */
    private function rejection(Throwable $exception): HTTPResponse
    {
        return match (true) {
            $exception instanceof OAuthServerException => $this->oauthRejection($exception),
            $exception instanceof RateLimitException => $this->failure($exception, 429, ['Retry-After' => '60']),
            $exception instanceof TransportException => $this->failure($exception, $exception->getCode()),
            default => $this->failure($exception, 503, ['Retry-After' => '10']),
        };
    }

    /** Failed denial auditing remains an explicit infrastructure failure. */
    private function oauthRejection(OAuthServerException $exception): HTTPResponse
    {
        try {
            (new AuditWriter())->write('oauth_request', 'denied');
            return $this->issuerResponse($exception->generateHttpResponse(new Response()));
        } catch (Throwable $failure) {
            return $this->failure($failure, 503, ['Retry-After' => '10']);
        }
    }

    /** All authorization redirects, including validation errors, identify the configured issuer. */
    protected function issuerResponse(ResponseInterface $response): HTTPResponse
    {
        $location = $response->getHeaderLine('Location');
        if ($location !== '') {
            $issuer = (new OAuthServer())->identity()->issuer;
            $response = $response->withHeader('Location', $location . (str_contains($location, '?') ? '&' : '?')
                . 'iss=' . rawurlencode($issuer));
        }
        return (new HttpBridge())->response($response->withHeader('Cache-Control', 'no-store'));
    }

    /** Consent and grant pages must not be cached or embedded for clickjacking. */
    private function secureResponse(HTTPResponse $response): HTTPResponse
    {
        return $response->addHeader('Cache-Control', 'no-store')
            ->addHeader('X-Frame-Options', 'DENY')
            ->addHeader('Content-Security-Policy', "frame-ancestors 'none'; base-uri 'none'");
    }

    /** Builds a trusted endpoint URI while preserving actual Host/Origin for validation. */
    protected function psrRequest(HTTPRequest $request, string $uri): ServerRequestInterface
    {
        $result = (new HttpBridge())->request($request, $uri, [
            'REMOTE_ADDR' => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
        (new TransportGuard())->check($result);
        if ($request->getScheme() !== parse_url($uri, PHP_URL_SCHEME)) {
            throw new TransportException('The request must use the configured transport scheme.', 403);
        }
        return $result;
    }

    /** Logs only class/status metadata; secrets cannot enter exception messages in logs. */
    private function failure(Throwable $exception, int $status, array $headers = []): HTTPResponse
    {
        Injector::inst()->get(LoggerInterface::class)->warning('MCP endpoint rejected a request.', [
            'exception_class' => get_class($exception), 'status' => $status,
        ]);
        $response = new HTTPResponse('MCP request could not be completed.', $status);
        foreach ($headers + ['Cache-Control' => 'no-store'] as $name => $value) {
            $response->addHeader($name, $value);
        }
        return $response;
    }
}
