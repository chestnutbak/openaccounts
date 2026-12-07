<?php

declare(strict_types=1);

namespace OpenAccounts\Updates;

final class ReleaseChecker
{
    private const API = 'https://api.github.com/repos/chestnutbak/openaccounts/releases';
    private const CACHE_SECONDS = 3600;

    /** @param null|\Closure(string): string $fetch */
    public function __construct(private string $storage, private ?\Closure $fetch = null, private string $token = '')
    {
        if ($token !== '' && !preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $token)) {
            throw new \InvalidArgumentException('Invalid GitHub token format.');
        }
    }

    /** @return ?array{date: string, revision: string} */
    public static function version(string $tag): ?array
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:\.([2-9]|[1-9]\d+))?$/D', $tag, $matches)
            || !checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            return null;
        }
        return ['date' => $matches[1].'-'.$matches[2].'-'.$matches[3], 'revision' => $matches[4] ?? '1'];
    }

    public static function compare(string $left, string $right): int
    {
        $a = self::version($left);
        $b = self::version($right);
        if ($a === null || $b === null) {
            throw new \InvalidArgumentException('Cannot compare invalid release versions.');
        }
        $date = strcmp($a['date'], $b['date']);
        if ($date !== 0) {
            return $date;
        }
        return strlen($a['revision']) <=> strlen($b['revision']) ?: strcmp($a['revision'], $b['revision']);
    }

    /**
     * @param list<mixed> $releases
     */
    public static function latest(array $releases): ?string
    {
        $latest = null;
        foreach ($releases as $release) {
            if (!is_array($release) || !isset($release['tag_name'], $release['draft'], $release['prerelease'])
                || !is_string($release['tag_name']) || !is_bool($release['draft']) || !is_bool($release['prerelease'])) {
                throw new \RuntimeException('GitHub returned an invalid release record.');
            }
            $tag = $release['tag_name'];
            if ($release['draft'] || $release['prerelease'] || self::version($tag) === null) {
                continue;
            }
            if ($latest === null || self::compare($tag, $latest) > 0) {
                $latest = $tag;
            }
        }
        return $latest;
    }

    /** @return array{latest: ?string, checked_at: int} */
    public function check(bool $force = false): array
    {
        $path = $this->storage.'/release-check.json';
        $lock = fopen($this->storage.'/release-check.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open update-check lock in private storage.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock update-check cache.');
            }
            if (!$force && is_file($path)) {
                $contents = file_get_contents($path);
                if ($contents === false) {
                    throw new \RuntimeException('Cannot read update-check cache.');
                }
                $cached = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($cached) || !array_key_exists('latest', $cached) || !isset($cached['checked_at'])
                    || !is_int($cached['checked_at']) || ($cached['latest'] !== null && (!is_string($cached['latest']) || self::version($cached['latest']) === null))) {
                    throw new \RuntimeException('Update-check cache is invalid.');
                }
                if ($cached['checked_at'] <= time() && $cached['checked_at'] > time() - self::CACHE_SECONDS) {
                    return ['latest' => $cached['latest'], 'checked_at' => $cached['checked_at']];
                }
            }
            $latest = null;
            for ($page = 1; $page <= 20; ++$page) {
                $body = $this->fetch === null ? $this->download(self::API.'?per_page=100&page='.$page) : ($this->fetch)(self::API.'?per_page=100&page='.$page);
                $releases = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($releases) || !array_is_list($releases) || count($releases) > 100) {
                    throw new \RuntimeException('GitHub returned an invalid release list.');
                }
                $candidate = self::latest($releases);
                if ($candidate !== null && ($latest === null || self::compare($candidate, $latest) > 0)) {
                    $latest = $candidate;
                }
                if (count($releases) < 100) {
                    $result = ['latest' => $latest, 'checked_at' => time()];
                    if (file_put_contents($path, json_encode($result, JSON_THROW_ON_ERROR), LOCK_EX) === false) {
                        throw new \RuntimeException('Cannot write update-check cache.');
                    }
                    return $result;
                }
            }
            throw new \RuntimeException('Too many GitHub release pages to check safely.');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function download(string $url): string
    {
        $headers = "Accept: application/vnd.github+json\r\nUser-Agent: OpenAccounts-update-check\r\nX-GitHub-Api-Version: 2022-11-28\r\n";
        if ($this->token !== '') {
            $headers .= 'Authorization: Bearer '.$this->token."\r\n";
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'GET', 'timeout' => 3, 'ignore_errors' => true, 'follow_location' => 0,
                'header' => $headers,
            ],
        ]);
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            throw new \RuntimeException('Cannot connect to GitHub. Check HTTPS support and network access.');
        }
        try {
            $metadata = stream_get_meta_data($stream);
            $headers = $metadata['wrapper_data'] ?? [];
            if (!is_array($headers) || !isset($headers[0]) || !preg_match('/^HTTP\/\S+ 200(?: |$)/', $headers[0])) {
                throw new \RuntimeException('GitHub did not accept the update check. Check network access and API rate limits.');
            }
            $body = stream_get_contents($stream, 4_000_001);
            if ($body === false || strlen($body) > 4_000_000) {
                throw new \RuntimeException('GitHub returned an unreadable or oversized release list.');
            }
            return $body;
        } finally {
            fclose($stream);
        }
    }
}
