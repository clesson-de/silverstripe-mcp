<?php

declare(strict_types=1);

if (getenv('MCP_ALLOW_TEST_DATABASE') !== '1') {
    throw new RuntimeException('Set MCP_ALLOW_TEST_DATABASE=1 only for an isolated test database.');
}
if (!str_starts_with(getenv('SS_DATABASE_NAME') ?: '', 'mcp_contracts_')) {
    throw new RuntimeException('Integration tests require an explicitly named mcp_contracts_ database.');
}
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/Fixture/Page.php';
require __DIR__ . '/Fixture/PageController.php';
require dirname(__DIR__) . '/vendor/silverstripe/framework/tests/bootstrap.php';
