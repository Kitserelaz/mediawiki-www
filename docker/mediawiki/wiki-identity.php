<?php

function farmWikiUsesShortArticlePath(string $canonical): bool {
    return getenv('MW_FARM_RUNTIME') === 'native'
        && preg_match('~^https://[a-z0-9][a-z0-9-]{0,62}\.nozomi\.wiki/?$~D', $canonical) === 1;
}

// An alias is the exact database stem of a hyphenated built-in wiki.
// Never derive the redirect target from a request header or a customer domain.
function farmWikiAliasTarget(string $wiki, string $url): ?string {
    if (!preg_match('~^https://([a-z0-9]+(?:-[a-z0-9]+)+)\.nozomi\.wiki/?$~D', $url, $match)
        || strlen($match[1]) > 63 || str_replace('-', '', $match[1]) . 'wiki' !== $wiki
    ) {
        return null;
    }
    return rtrim($url, '/');
}

function farmPublishAliasMarker(string $directory, string $wiki): void {
    if (!preg_match('/^[a-z0-9]{1,60}wiki$/D', $wiki)) {
        throw new InvalidArgumentException('Invalid wiki alias identifier');
    }
    $marker = "$directory/.alias-$wiki";
    if (is_file($marker)) {
        return;
    }
    $temp = tempnam($directory, '.new-alias-');
    if ($temp === false) {
        throw new RuntimeException('Could not allocate a wiki alias marker');
    }
    try {
        if (!chmod($temp, 0644) || !rename($temp, $marker)) {
            throw new RuntimeException('Could not publish a wiki alias marker');
        }
    } finally {
        if (is_file($temp)) {
            unlink($temp);
        }
    }
}

function farmNumericIdsEnabled(): bool {
    return getenv('MW_NUMERIC_WIKI_IDS') === '1';
}

function farmWikiRegistry(bool $refresh = false): array {
    static $registry;
    if (!farmNumericIdsEnabled()) {
        return [];
    }
    if ($registry === null || $refresh) {
        $file = (rtrim(getenv('MW_INSTALL_PATH') ?: '/var/www/mediawiki', '/') . '/cw_cache/wiki-identities.json');
        $data = is_readable($file) ? file_get_contents($file) : false;
        if ($data === false) {
            throw new RuntimeException('Numeric wiki identity registry is unavailable');
        }
        $registry = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
    }
    return $registry;
}

function farmWikiId(string $wiki): string {
    return farmWikiRegistry()['aliases'][$wiki] ?? $wiki;
}

function farmWikiAuthSegment(string $wiki): string {
    if (preg_match('/^([1-9][0-9]*)wiki$/D', $wiki, $match) && farmWikiIdentity($wiki)) {
        return $match[1];
    }
    return $wiki;
}

function farmWikiIdFromAuthSegment(string $segment): string {
    if (preg_match('/^[1-9][0-9]*$/D', $segment) && farmWikiIdentity($segment . 'wiki')) {
        return $segment . 'wiki';
    }
    return farmWikiId($segment);
}

function farmWikiIdentity(string $wiki): array {
    return farmWikiRegistry()['wikis'][farmWikiId($wiki)] ?? [];
}

function farmWikiBuiltinUrl(string $wiki): ?string {
    $host = farmWikiIdentity($wiki)['farm_host'] ?? null;
    return $host === null ? null : 'https://' . $host;
}

function farmWikiStorageKey(string $wiki): string {
    return farmWikiIdentity($wiki)['storage'] ?? $wiki;
}

function farmWikiHostId(string $host): ?string {
    $host = strtolower(rtrim(preg_replace('/:[0-9]+$/D', '', $host), '.'));
    return farmWikiRegistry()['hosts'][$host] ?? null;
}
