<?php

namespace App\EventSubscriber;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Configure SQLite (busy_timeout + journal WAL) pour éviter les erreurs « database is locked »
 * entre le serveur web du panel, les commandes en arrière-plan (app:judge) et deploy.py.
 */
final class SqliteSubscriber
{
    private bool $configured = false;

    public function __construct(private Connection $connection)
    {
    }

    #[AsEventListener(KernelEvents::REQUEST, priority: 256)]
    #[AsEventListener(ConsoleEvents::COMMAND, priority: 256)]
    public function configure(): void
    {
        if ($this->configured || !str_contains(strtolower($this->connection->getDriver()::class), 'sqlite')) {
            return;
        }
        $this->configured = true;
        $this->connection->executeStatement('PRAGMA busy_timeout = 10000');
        $this->connection->executeStatement('PRAGMA journal_mode = WAL');
    }
}
