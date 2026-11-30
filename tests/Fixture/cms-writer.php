<?php

declare(strict_types=1);

use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Environment;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\Connect\TempDatabase;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use SilverStripe\Versioned\Versioned;
use Clesson\MCP\Constant\Access;
use Clesson\MCP\Content\RecordService;
use Clesson\MCP\Content\RequestContext;
use Clesson\MCP\Service\ServerConfiguration;
use Clesson\MCP\Tests\Fixture\McpWriteBarrier;
use Mcp\Server\Authorization\AccessToken;

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

require dirname(__DIR__) . '/integration-bootstrap.php';

[$script, $database, $recordId, $memberId] = $argv;
$revision = $argv[4] ?? null;
if (preg_match('/^ss_tmpdb_[0-9]+_[0-9]+$/D', $database) !== 1
    || !ctype_digit($recordId) || !ctype_digit($memberId)
    || ($revision !== null && preg_match('/^[a-f0-9]{64}$/D', $revision) !== 1)) {
    throw new RuntimeException('A private native test database and fixture identities are required.');
}

SapphireTest::start();
Config::modify()->set(TempDatabase::class, 'teardown_on_exit', false);
$connection = DB::get_conn();
$connection->selectDatabase($database, false);
try {
    Versioned::set_stage(Versioned::DRAFT);
    $member = Member::get()->byID((int) $memberId);
    Security::setCurrentUser($member);
    $page = Page::get()->byID((int) $recordId);
    if ($member === null || $page === null || !$page->canEdit($member)) {
        throw new RuntimeException('The competing CMS fixture writer must have native edit permission.');
    }
    if ($revision === null) {
        $connection->transactionStart();
        $page->Title = 'Competing CMS edit';
        $page->write();
        echo "ready\n";
        flush();
        usleep(500000);
        $connection->transactionEnd();
    } else {
        Config::modify()->set(ServerConfiguration::class, 'types', ['page' => [
            'class' => Page::class, 'reviewed_writes' => true,
            'fields' => ['Title' => ['type' => 'string', 'readable' => true, 'writable' => true]],
        ]]);
        Config::modify()->set(ServerConfiguration::class, 'clients', ['test-client' => [
            'enabled' => true, 'name' => 'Competing fixture', 'redirect_uris' => ['https://client.example.test/callback'],
            'scopes' => [Access::READ, Access::CREATE, Access::UPDATE],
        ]]);
        Page::add_extension(McpWriteBarrier::class);
        $token = new AccessToken([Access::READ, Access::CREATE, Access::UPDATE], [
            'sub' => (string) $member->ID, 'client_id' => 'test-client', 'iss' => 'https://cms.example.test/mcp-oauth',
        ]);
        (new RecordService(new RequestContext($token)))->update(
            'page', $page->ID, ['Title' => 'Competing MCP edit'], $revision
        );
    }
    echo "committed\n";
} finally {
    if ($connection->transactionDepth() > 0) {
        $connection->transactionRollback();
    }
    $connection->selectDatabase(Environment::getEnv('SS_DATABASE_NAME'), false);
}
