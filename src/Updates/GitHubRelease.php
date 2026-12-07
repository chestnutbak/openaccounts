<?php

declare(strict_types=1);

namespace OpenAccounts\Updates;

final class GitHubRelease
{
    private const API = 'https://api.github.com/repos/chestnutbak/openaccounts';

    public function __construct(private string $token = '')
    {
        if ($token !== '' && !preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $token)) {
            throw new \InvalidArgumentException('Invalid GitHub token format.');
        }
    }

    /**
     * Download a published release's GitHub-generated source archive and its
     * separately published dependencies and checksums into an empty directory.
     */
    public function download(string $tag, string $directory): void
    {
        if (ReleaseChecker::version($tag) === null) {
            throw new \RuntimeException('Invalid release tag.');
        }
        if (!is_dir($directory) || (scandir($directory) ?: []) !== ['.', '..']) {
            throw new \RuntimeException('Release download directory must already exist and be empty.');
        }
        $metadataFile = $directory.'/release.json';
        try {
            $this->transfer(self::API.'/releases/tags/'.rawurlencode($tag), 'application/vnd.github+json', $metadataFile, 4_000_000);
            $metadata = file_get_contents($metadataFile);
            if ($metadata === false) {
                throw new \RuntimeException('Cannot read release metadata.');
            }
            $assets = self::assets(json_decode($metadata, true, 512, JSON_THROW_ON_ERROR), $tag);
            $this->transfer(self::API.'/releases/assets/'.$assets['SHA256SUMS'], 'application/octet-stream', $directory.'/SHA256SUMS', 4096);
            $this->transfer(self::API.'/zipball/'.rawurlencode($tag), 'application/vnd.github+json', $directory.'/source.zip', 150_000_000);
            $this->transfer(self::API.'/releases/assets/'.$assets['release-dependencies.zip'], 'application/octet-stream', $directory.'/release-dependencies.zip', 150_000_000);
        } finally {
            if (is_file($metadataFile) && !unlink($metadataFile)) {
                throw new \RuntimeException('Cannot remove temporary release metadata.');
            }
        }
    }

    /** @return array{'SHA256SUMS': int, 'release-dependencies.zip': int} */
    public static function assets(mixed $release, string $tag): array
    {
        if (!is_array($release) || ($release['tag_name'] ?? null) !== $tag || ($release['draft'] ?? null) !== false || ($release['prerelease'] ?? null) !== false || !isset($release['assets']) || !is_array($release['assets']) || !array_is_list($release['assets'])) {
            throw new \RuntimeException('GitHub release is missing, unpublished, or invalid.');
        }
        $assets = [];
        foreach ($release['assets'] as $asset) {
            if (!is_array($asset) || !isset($asset['name']) || !is_string($asset['name'])) {
                throw new \RuntimeException('Invalid GitHub release asset.');
            }
            if (!in_array($asset['name'], ['SHA256SUMS', 'release-dependencies.zip'], true)) {
                continue;
            }
            if (isset($assets[$asset['name']]) || !isset($asset['id']) || !is_int($asset['id']) || $asset['id'] < 1 || ($asset['state'] ?? null) !== 'uploaded') {
                throw new \RuntimeException('Release asset is duplicated or not ready.');
            }
            $assets[$asset['name']] = $asset['id'];
        }
        if (!isset($assets['SHA256SUMS'], $assets['release-dependencies.zip'])) {
            throw new \RuntimeException('Release is missing its production dependency bundle or SHA256SUMS.');
        }
        return ['SHA256SUMS' => $assets['SHA256SUMS'], 'release-dependencies.zip' => $assets['release-dependencies.zip']];
    }

    private function transfer(string $url, string $accept, string $target, int $limit): void
    {
        $output = fopen($target, 'xb');
        if ($output === false) {
            throw new \RuntimeException('Cannot create a release download file.');
        }
        try {
            for ($redirect = 0; $redirect <= 3; ++$redirect) {
                $parts = parse_url($url);
                $host = is_array($parts) ? ($parts['host'] ?? '') : '';
                if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
                    || !in_array($host, ['api.github.com', 'codeload.github.com', 'release-assets.githubusercontent.com', 'objects.githubusercontent.com', 'github.com'], true)
                    || isset($parts['user']) || isset($parts['pass']) || (isset($parts['port']) && $parts['port'] !== 443)
                    || preg_match('/[\r\n]/', $url)) {
                    throw new \RuntimeException('GitHub returned an unsafe download address.');
                }
                $headers = "Accept: ".$accept."\r\nUser-Agent: OpenAccounts-release-updater\r\nX-GitHub-Api-Version: 2022-11-28\r\n";
                if ($host === 'api.github.com' && $this->token !== '') {
                    $headers .= 'Authorization: Bearer '.$this->token."\r\n";
                }
                $context = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0, 'header' => $headers]]);
                $input = @fopen($url, 'rb', false, $context);
                if ($input === false) {
                    throw new \RuntimeException('Cannot connect to GitHub for release download.');
                }
                try {
                    $meta = stream_get_meta_data($input);
                    $responseHeaders = $meta['wrapper_data'] ?? [];
                    if (!is_array($responseHeaders) || !isset($responseHeaders[0]) || !preg_match('/^HTTP\/\S+ (\d{3})(?: |$)/', $responseHeaders[0], $match)) {
                        throw new \RuntimeException('Invalid GitHub download response.');
                    }
                    $status = (int) $match[1];
                    if (in_array($status, [301, 302, 303, 307, 308], true)) {
                        $location = null;
                        foreach ($responseHeaders as $header) {
                            if (is_string($header) && preg_match('/^Location:\s*(\S+)\s*$/iD', $header, $locationMatch)) {
                                if ($location !== null) {
                                    throw new \RuntimeException('GitHub returned multiple redirect locations.');
                                }
                                $location = $locationMatch[1];
                            }
                        }
                        if ($location === null) {
                            throw new \RuntimeException('GitHub download redirect has no destination.');
                        }
                        $url = $location;
                        continue;
                    }
                    if ($status !== 200) {
                        throw new \RuntimeException('GitHub release download failed. Check release access and token permissions.');
                    }
                    $length = null;
                    foreach ($responseHeaders as $header) {
                        if (is_string($header) && preg_match('/^Content-Length:\s*(\d+)\s*$/iD', $header, $lengthMatch)) {
                            if ($length !== null || strlen($lengthMatch[1]) > 9 || (int) $lengthMatch[1] > $limit) {
                                throw new \RuntimeException('GitHub release download has an invalid size.');
                            }
                            $length = (int) $lengthMatch[1];
                        }
                    }
                    self::copyBody($input, $output, $limit, $length);
                    return;
                } finally {
                    fclose($input);
                }
            }
            throw new \RuntimeException('Too many GitHub download redirects.');
        } finally {
            fclose($output);
        }
    }

    /** @param resource $input
     * @param resource $output
     */
    private static function copyBody($input, $output, int $limit, ?int $length): void
    {
        $copied = 0;
        $idle = 0;
        while ($length === null || $copied < $length) {
            $count = stream_copy_to_stream($input, $output, $limit + 1 - $copied);
            if ($count === false) {
                throw new \RuntimeException('Cannot write the complete release download.');
            }
            $copied += $count;
            $state = stream_get_meta_data($input);
            if ($copied > $limit || ($length !== null && $copied > $length) || $state['timed_out']) {
                throw new \RuntimeException('Release download failed or exceeded its size limit.');
            }
            if (feof($input)) {
                break;
            }
            if ($count !== 0) {
                $idle = 0;
                continue;
            }
            $byte = fread($input, 1);
            if ($byte === false || ($byte !== '' && fwrite($output, $byte) !== 1)) {
                throw new \RuntimeException('Cannot read the complete release download.');
            }
            if ($byte !== '') {
                ++$copied;
                if ($copied > $limit || ($length !== null && $copied > $length)) {
                    throw new \RuntimeException('Release download exceeded its size limit.');
                }
                $idle = 0;
            } elseif (!feof($input) && ++$idle >= 8) {
                throw new \RuntimeException('Release download stalled before completion.');
            }
        }
        $state = stream_get_meta_data($input);
        self::verifyTransfer($copied, $limit, $length, feof($input), $state['timed_out']);
    }

    private static function verifyTransfer(int|false $copied, int $limit, ?int $length, bool $eof, bool $timedOut): void
    {
        if ($copied === false || $copied > $limit || $timedOut || ($length !== null ? $copied !== $length : !$eof)) {
            throw new \RuntimeException('Release download failed or exceeded its size limit.');
        }
    }
}
