<?php

declare(strict_types=1);

namespace Infocyph\DBLayer\Migration;

use Infocyph\DBLayer\Connection\Connection;
use InvalidArgumentException;

final readonly class SeedRunner
{
    public function __construct(private Connection $connection) {}

    /**
     * Execute explicit seed definitions in the supplied order.
     *
     * @param iterable<mixed> $seeders
     * @return int number of executed seeders
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \Infocyph\DBLayer\Exceptions\TransactionException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \LogicException
     * @throws \Throwable
     */
    public function run(iterable $seeders, bool $transactional = true): int
    {
        $resolved = $this->resolve($seeders);
        $run = fn(): int => $this->execute($resolved);

        if (!$transactional) {
            return $run();
        }

        $result = $this->connection->transaction($run);
        if (!is_int($result)) {
            throw new \LogicException('Transactional seed execution returned an invalid count.');
        }

        return $result;
    }

    /**
     * @param list<Seeder|callable> $seeders
     * @throws \Throwable
     */
    private function execute(array $seeders): int
    {
        $executed = 0;
        /** @var SeedContext|null $context */
        $context = null;
        $context = new SeedContext(
            $this->connection,
            function (iterable $children) use (&$context, &$executed): int {
                if ($context === null) {
                    throw new \LogicException('Seed execution context is not active.');
                }

                return $this->executeManifest($this->resolve($children), $context, $executed);
            },
        );

        try {
            return $this->executeManifest($seeders, $context, $executed);
        } finally {
            $context->close();
        }
    }

    /**
     * @param list<Seeder|callable> $seeders
     * @throws \Throwable
     */
    private function executeManifest(array $seeders, SeedContext $context, int &$executed): int
    {
        $before = $executed;
        foreach ($seeders as $seeder) {
            if ($seeder instanceof Seeder) {
                $seeder->run($this->connection, $context);
            } else {
                $seeder($this->connection, $context);
            }

            ++$executed;
        }

        return $executed - $before;
    }

    /**
     * @param iterable<mixed> $seeders
     * @return list<Seeder|callable>
     * @throws \InvalidArgumentException
     */
    private function resolve(iterable $seeders): array
    {
        $resolved = [];

        foreach ($seeders as $seeder) {
            if (!$seeder instanceof Seeder && !is_callable($seeder)) {
                throw new InvalidArgumentException('Seed definitions must implement Seeder or be callable.');
            }
            $resolved[] = $seeder;
        }

        return $resolved;
    }
}
