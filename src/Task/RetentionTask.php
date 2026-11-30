<?php

declare(strict_types=1);

namespace Clesson\MCP\Task;

use Clesson\MCP\Constant\Configuration;
use Clesson\MCP\Service\RetentionService;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;
use SilverStripe\Security\Security;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Runs bounded retention batches with an explicitly authorized administrative context.
 *
 * @package Clesson\MCP
 * @subpackage Task
 */
class RetentionTask extends BuildTask
{
    protected static string $commandName = 'mcp-retention';
    protected string $title = 'MCP metadata retention';
    protected static string $description = 'Removes expired MCP runtime metadata, grant families and audit events.';
    private static ?string $cli_user_email = null;

    /** Restores any existing native Member context after CLI or browser execution. */
    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $previous = Security::getCurrentUser();
        try {
            if (!$this->authorize($output)) {
                return Command::FAILURE;
            }
            $result = Injector::inst()->create(RetentionService::class)->run();
            $output->writeln(_t(
                __CLASS__ . '.REMOVED',
                'Removed {count} expired metadata records.',
                ['count' => array_sum($result)]
            ));
            return Command::SUCCESS;
        } finally {
            Security::setCurrentUser($previous);
        }
    }

    /** A scheduled CLI invocation must identify an administrator, not silently impersonate one. */
    private function authorize(PolyOutput $output): bool
    {
        if (PHP_SAPI === 'cli') {
            $email = self::config()->get(Configuration::CLI_USER_EMAIL);
            $member = is_string($email) && $email !== '' ? Member::get()->find('Email', $email) : null;
            Security::setCurrentUser($member);
        }
        if (!Permission::check('ADMIN', 'any', Security::getCurrentUser())) {
            $output->writeln('<error>' . _t(
                __CLASS__ . '.ADMIN_REQUIRED',
                'An explicit administrator context is required.'
            ) . '</error>');
            return false;
        }
        return true;
    }
}
