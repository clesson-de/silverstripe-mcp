<?php

declare(strict_types=1);

namespace Clesson\MCP\Tests\Fixture;

use RuntimeException;
use SilverStripe\ORM\DB;
use SilverStripe\Core\Environment;

/**
 * Runs a separate CMS or MCP writer against the parent test's exact temporary database.
 *
 * @package Clesson\MCP
 * @subpackage Tests
 */
final class CompetingWriter
{
    private mixed $process = null;
    /** @var array<int, resource> */
    private array $pipes = [];

    /** Readiness is emitted only after the competing native write has acquired its real database locks. */
    public function start(int $recordId, int $memberId, ?string $revision = null): void
    {
        $command = [PHP_BINARY, __DIR__ . '/cms-writer.php', DB::get_conn()->getSelectedDatabase(),
            (string) $recordId, (string) $memberId];
        if ($revision !== null) {
            $command[] = $revision;
        }
        $environment = getenv();
        $environment['MCP_ENCRYPTION_KEY'] = Environment::getEnv('MCP_ENCRYPTION_KEY') ?? '';
        $this->process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->pipes,
            env_vars: $environment
        );
        if (!is_resource($this->process)) {
            throw new RuntimeException('Unable to start the competing native fixture writer.');
        }
        fclose($this->pipes[0]);
        unset($this->pipes[0]);
        stream_set_timeout($this->pipes[1], 15);
        if (fgets($this->pipes[1]) !== "ready\n") {
            stream_set_blocking($this->pipes[2], false);
            throw new RuntimeException(
                'The competing native fixture writer did not acquire its locks: '
                    . stream_get_contents($this->pipes[2])
            );
        }
    }

    /** Requires an actual successful native commit, not only successful process startup. */
    public function finish(): void
    {
        $output = stream_get_contents($this->pipes[1]);
        $errors = stream_get_contents($this->pipes[2]);
        $this->closePipes();
        $status = proc_close($this->process);
        $this->process = null;
        if ($status !== 0 || trim($output) !== 'committed') {
            throw new RuntimeException('Competing native writer failed: ' . $errors);
        }
    }

    /** Stops only this fixture process if a scenario fails before successful completion. */
    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            $this->closePipes();
            proc_close($this->process);
            $this->process = null;
        }
    }

    /** Removes only pipe handles belonging to this exact child process. */
    private function closePipes(): void
    {
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        $this->pipes = [];
    }
}
