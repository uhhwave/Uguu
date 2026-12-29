<?php

declare(strict_types=1);

namespace Pomf\Uguu\Classes;

use Random\Randomizer;

/**
 * Request-scoped services: configuration, database, response and randomness.
 *
 * No global error/shutdown handlers are installed here. Unexpected failures
 * surface as exceptions and are formatted by the HTTP adapter using the
 * caller's requested output type.
 */
class Connector
{
    public array $CONFIG;
    public Database $db;
    public Response $response;
    public Randomizer $randomizer;
    public int $currentTime;

    // Kept for compatibility with existing callers.
    public \PDO $DB;
    public string $dbType;

    public function __construct(?array $config = null, ?Response $response = null, ?Database $db = null)
    {
        $this->CONFIG = $config ?? Config::load();
        $this->response = $response ?? new Response('json');
        $this->db = $db ?? new Database($this->CONFIG);
        $this->DB = $this->db->DB;
        $this->dbType = $this->db->dbType;
        $this->randomizer = new Randomizer();
        $this->currentTime = time();
    }
}
