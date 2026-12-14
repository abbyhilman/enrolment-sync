<?php

declare(strict_types=1);

namespace EnrolmentSync\Config;

final readonly class DatabaseConfig
{
    public function __construct(
        public string $host,
        public int $port,
        public string $database,
        public string $user,
        public string $password,
    ) {
        if ($this->host === '') {
            throw new ConfigurationException('Database host must not be empty.');
        }

        if ($this->port < 1 || $this->port > 65535) {
            throw new ConfigurationException('Database port must be between 1 and 65535.');
        }

        if ($this->database === '') {
            throw new ConfigurationException('Database name must not be empty.');
        }

        if ($this->user === '') {
            throw new ConfigurationException('Database user must not be empty.');
        }
    }

    /**
     * @param array<string, mixed> $env
     */
    public static function fromArray(array $env): self
    {
        $databaseUrl = self::readOptionalString($env, 'DATABASE_URL');
        if ($databaseUrl !== null) {
            return self::fromUrl($databaseUrl);
        }

        $host = self::readRequiredString($env, 'DB_HOST');
        $portRaw = self::readOptionalString($env, 'DB_PORT') ?? '5432';
        $port = self::parsePort($portRaw);
        $database = self::readRequiredString($env, 'DB_NAME');
        $user = self::readRequiredString($env, 'DB_USER');
        $password = self::readStringAllowEmpty($env, 'DB_PASSWORD');

        return new self(
            host: $host,
            port: $port,
            database: $database,
            user: $user,
            password: $password,
        );
    }

    public static function fromEnvironment(): self
    {
        return self::fromArray(getenv());
    }

    public function toPdoDsn(): string
    {
        return sprintf(
            'pgsql:host=%s;port=%d;dbname=%s',
            $this->host,
            $this->port,
            $this->database,
        );
    }

    public function withDatabase(string $database): self
    {
        return new self(
            host: $this->host,
            port: $this->port,
            database: trim($database),
            user: $this->user,
            password: $this->password,
        );
    }

    private static function fromUrl(string $url): self
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new ConfigurationException('DATABASE_URL is malformed.');
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme !== 'postgres' && $scheme !== 'postgresql') {
            throw new ConfigurationException('DATABASE_URL must use postgres:// or postgresql:// scheme.');
        }

        $host = isset($parts['host']) ? trim($parts['host']) : '';
        $port = $parts['port'] ?? 5432;
        $database = isset($parts['path']) ? ltrim(rawurldecode($parts['path']), '/') : '';
        $user = isset($parts['user']) ? rawurldecode($parts['user']) : '';
        $password = isset($parts['pass']) ? rawurldecode($parts['pass']) : '';

        return new self(
            host: $host,
            port: $port,
            database: $database,
            user: $user,
            password: $password,
        );
    }

    /**
     * @param array<string, mixed> $env
     */
    private static function readOptionalString(array $env, string $key): ?string
    {
        if (!array_key_exists($key, $env) || !is_scalar($env[$key])) {
            return null;
        }

        $value = trim((string) $env[$key]);
        return $value === '' ? null : $value;
    }

    /**
     * @param array<string, mixed> $env
     */
    private static function readRequiredString(array $env, string $key): string
    {
        $value = self::readOptionalString($env, $key);
        if ($value === null) {
            throw new ConfigurationException(sprintf('Missing required environment variable: %s.', $key));
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $env
     */
    private static function readStringAllowEmpty(array $env, string $key): string
    {
        if (!array_key_exists($key, $env)) {
            throw new ConfigurationException(sprintf('Missing required environment variable: %s.', $key));
        }

        if (!is_scalar($env[$key])) {
            throw new ConfigurationException(sprintf('Environment variable %s must be a scalar string.', $key));
        }

        return (string) $env[$key];
    }

    private static function parsePort(string $portRaw): int
    {
        if (!ctype_digit($portRaw)) {
            throw new ConfigurationException('DB_PORT must be an integer between 1 and 65535.');
        }

        return (int) $portRaw;
    }
}
