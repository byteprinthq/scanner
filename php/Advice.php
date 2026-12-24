<?php

declare(strict_types=1);

namespace Scanner;

use Pterodactyl\Facades\Daemon;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** A few simple things about a Minecraft server that open a door, each with the page where it is changed. Only settings files are read. */
final class Advice
{
    /** More operators than this is worth a thought. */
    private const int MANY = 4;

    /** @var array<string, true>|null names in the folder of the server */
    private ?array $root = null;

    private readonly Files $files;

    public function __construct(private readonly Server $server)
    {
        $this->files = new Files($server);
    }

    /** @return array{game: bool, items: list<array<string, mixed>>} */
    public function all(User $user): array
    {
        if (! $this->has('server.properties')) {
            return ['game' => false, 'items' => []];
        }
        $set = self::properties((string) $this->files->text('server.properties'));
        $offline = ($set['online-mode'] ?? 'true') === 'false';
        $proxy = $offline && $this->behindProxy();
        $operators = array_values(array_filter(array_column((array) json_decode($this->has('ops.json') ? (string) $this->files->text('ops.json') : '[]', true), 'name'), is_string(...)));
        $config = fn (): array => $this->page($user, 'config', 'ext.config.view', 'server.properties');
        $items = [];
        if ($offline && ! $proxy) {
            $items[] = ['id' => 'offline', 'weight' => 'act', 'names' => ['count' => count($operators)], 'link' => $config()];
        }
        if ($proxy) {
            $items[] = ['id' => 'proxy', 'weight' => 'think', 'names' => [], 'link' => $this->page($user, 'network', 'ext.network.view', 'server.properties')];
        }
        if (($set['enable-rcon'] ?? 'false') === 'true' && strlen($set['rcon.password'] ?? '') < 10) {
            $items[] = ['id' => 'rcon', 'weight' => 'act', 'names' => [], 'link' => $config()];
        }
        if (count($operators) > self::MANY) {
            $items[] = ['id' => 'operators', 'weight' => 'think', 'names' => ['count' => count($operators)], 'who' => array_slice($operators, 0, 12), 'link' => $this->page($user, 'players', 'ext.players.view', 'ops.json')];
        }
        if (($set['white-list'] ?? 'false') !== 'true' && ! $proxy) {
            $items[] = ['id' => 'whitelist', 'weight' => 'think', 'names' => [], 'link' => $this->page($user, 'players', 'ext.players.view', 'server.properties')];
        }

        return ['game' => true, 'items' => array_map(fn (array $one): array => $one + ['who' => []], $items)];
    }

    /** @return array<string, string> */
    public static function properties(string $text): array
    {
        $all = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^\s*([^#!=:\s][^=:\s]*)\s*[=:]\s*(.*?)\s*$/', $line, $part)) {
                $all[$part[1]] = $part[2];
            }
        }

        return $all;
    }

    /** Whether the server believes a proxy, which then checks the accounts. */
    private function behindProxy(): bool
    {
        $yes = fn (string $path, string $pattern): bool => preg_match($pattern, (string) $this->files->text($path)) === 1;

        return $this->has('spigot.yml') && $yes('spigot.yml', '/^\s+bungeecord:\s*true\b/m')
            || $this->has('config', 'paper-global.yml') && $yes('config/paper-global.yml', '/^\s+velocity:\s*\R(?:\s+(?!enabled)[\w-]+:.*\R)*\s+enabled:\s*true\b/m')
            || $this->has('paper.yml') && $yes('paper.yml', '/^\s+velocity-support:\s*\R(?:\s+(?!enabled)[\w-]+:.*\R)*\s+enabled:\s*true\b/m')
            || $this->has('config', 'FabricProxy-Lite.toml');
    }

    private function has(string $name, ?string $inside = null): bool
    {
        $names = fn (string $folder): array => array_fill_keys(array_column(Listing::of($this->server, $folder), 'name'), true);
        $this->root ??= $names('/');

        // A folder is only asked for when it is there: the node logs every other question as an error.
        return isset($this->root[$name]) && ($inside === null || isset($names('/'.$name)[$inside]));
    }

    /** Where it is changed: the page of an extension when the person has it, otherwise the file. @return array{extension?: string, file?: string}|null */
    private function page(User $user, string $extension, string $right, string $file): ?array
    {
        return match (true) {
            Extensions::isAvailable($extension) && $user->can($right, $this->server) => ['extension' => $extension, 'file' => $file],
            $user->can('file.read-content', $this->server) => ['file' => $file],
            default => null,
        };
    }
}
