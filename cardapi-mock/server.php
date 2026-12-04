<?php
declare(strict_types=1);

/**
 * Lightweight PHP mock of CardApi for local testing of Admin > Referential · Ban lists / Formats
 * when the private CardApi repository is not available locally.
 * Run with: php -S 0.0.0.0:8080 /app/server.php
 */

header('Content-Type: application/json; charset=utf-8');

const VALID_ENTRY_REGEX = '/^(?:[A-Z]{2}_\d+(?:_[A-Z0-9]+)?|ALT_[A-Z0-9]+_[A-Z0-9_]+)$/';

function cardapiMockRespond(int $status, mixed $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

function cardapiMockStatePath(): string
{
    $env = getenv('CARDAPI_MOCK_STATE');
    return is_string($env) && $env !== '' ? $env : sys_get_temp_dir() . '/cardapi-mock-state.json';
}

function cardapiMockAdminKey(): string
{
    $env = getenv('CARDAPI_ADMIN_KEY');
    return is_string($env) && $env !== '' ? $env : 'dev-admin-key';
}

function cardapiMockHeader(string $name): string
{
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    return isset($_SERVER[$serverKey]) ? trim((string) $_SERVER[$serverKey]) : '';
}

function cardapiMockDefaultState(): array
{
    $now = gmdate('c');
    return [
        'banlistGroups' => [
            [
                'code'      => 'constructed',
                'label'     => 'NUC · Standard · Frontier',
                'formats'   => ['nuc', 'standard', 'frontier'],
                'banned'    => ['BR_06'],
                'suspended' => ['OR_27_R1'],
            ],
        ],
        'formats' => [
            [
                'code'           => 'standard',
                'label'          => 'Standard',
                'banlistGroup'   => 'constructed',
                'banned'         => [],
                'suspended'      => [],
                'allowBanned'    => false,
                'allowSuspended' => false,
            ],
            [
                'code'           => 'nuc',
                'label'          => 'Standard No Unique',
                'aliases'        => ['standard-no-unique'],
                'banlistGroup'   => 'constructed',
                'banned'         => [],
                'suspended'      => [],
                'allowBanned'    => false,
                'allowSuspended' => false,
            ],
            [
                'code'           => 'frontier',
                'label'          => 'Frontier',
                'banlistGroup'   => 'constructed',
                'currentSeason'  => 'S5',
                'banned'         => [],
                'suspended'      => [],
                'allowBanned'    => false,
                'allowSuspended' => false,
                'seasons'        => [
                    [
                        'code'        => 'S4',
                        'label'       => 'Saison 4',
                        'allowlistId' => 'frontier_s04',
                        'banned'      => [],
                        'suspended'   => [],
                    ],
                    [
                        'code'        => 'S5',
                        'label'       => 'Saison 5',
                        'allowlistId' => 'frontier_s05',
                        'banned'      => ['AX_04_C'],
                        'suspended'   => [],
                    ],
                ],
            ],
            [
                'code'           => 'singleton',
                'label'          => 'Singleton',
                'banned'         => [],
                'suspended'      => [],
                'allowBanned'    => false,
                'allowSuspended' => false,
            ],
            [
                'code'           => 'casual',
                'label'          => 'Casual',
                'banned'         => [],
                'suspended'      => [],
                'allowBanned'    => false,
                'allowSuspended' => true,
            ],
            [
                'code'           => 'sandbox',
                'label'          => 'Sandbox',
                'banned'         => [],
                'suspended'      => [],
                'allowBanned'    => true,
                'allowSuspended' => true,
            ],
        ],
        'publication' => [
            'published'   => true,
            'upToDate'    => true,
            'version'     => 1,
            'publishedAt' => $now,
            'publishedBy' => 'seed',
            'url'         => null,
        ],
        'allowlists' => [
            ['id' => 'frontier_s04', 'publishedVersion' => 1],
            ['id' => 'frontier_s05', 'publishedVersion' => 2],
        ],
        'changes' => [
            [
                'entityType' => 'banlist',
                'entityKey'  => 'group:constructed',
                'operation'  => 'update',
                'actor'      => 'seed',
                'actorId'    => null,
                'reason'     => 'Initial dev mock banlist',
                'createdAt'  => $now,
                'releaseId'  => null,
                'before'     => json_encode(['banned' => [], 'suspended' => []], JSON_UNESCAPED_SLASHES),
                'after'      => json_encode(['banned' => ['BR_06'], 'suspended' => ['OR_27_R1']], JSON_UNESCAPED_SLASHES),
            ],
        ],
    ];
}

function cardapiMockSaveState(array $state): void
{
    $path = cardapiMockStatePath();
    $dir  = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    file_put_contents(
        $path,
        json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
        LOCK_EX
    );
}

function cardapiMockLoadState(): array
{
    $path = cardapiMockStatePath();
    if (!is_file($path)) {
        $state = cardapiMockDefaultState();
        cardapiMockSaveState($state);
        return $state;
    }
    $raw  = file_get_contents($path);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        $state = cardapiMockDefaultState();
        cardapiMockSaveState($state);
        return $state;
    }
    return $data;
}

function cardapiMockKnownFamilies(): array
{
    return [
        'BR_06' => ['familyId' => 106, 'name' => ['en_US' => 'Robin Hood', 'fr_FR' => 'Robin des Bois']],
        'OR_27' => ['familyId' => 227, 'name' => ['en_US' => 'Waru & Mack', 'fr_FR' => 'Waru & Mack']],
        'AX_04' => ['familyId' => 304, 'name' => ['en_US' => 'Foundry Mechanic', 'fr_FR' => 'Mécanicien de la Fonderie']],
        'LY_01' => ['familyId' => 401, 'name' => ['en_US' => 'Nevenka & Blotch', 'fr_FR' => 'Nevenka & Blotch']],
        'MU_01' => ['familyId' => 501, 'name' => ['en_US' => 'Teija & Nauraa', 'fr_FR' => 'Teija & Nauraa']],
        'YZ_01' => ['familyId' => 601, 'name' => ['en_US' => 'Akesha & Taru', 'fr_FR' => 'Akesha & Taru']],
        'BR_34' => ['familyId' => 134, 'name' => ['en_US' => 'Haven Bouncer', 'fr_FR' => 'Videur du Havre']],
        'OR_01' => ['familyId' => 201, 'name' => ['en_US' => 'Sierra & Oddball', 'fr_FR' => 'Sierra & Oddball']],
        'AX_01' => ['familyId' => 301, 'name' => ['en_US' => 'Sierra & Oddball', 'fr_FR' => 'Sierra & Oddball']],
        'BR_01' => ['familyId' => 101, 'name' => ['en_US' => 'Kojo & Booda', 'fr_FR' => 'Kojo & Booda']],
    ];
}

function cardapiMockResolveEntry(string $entry): array
{
    $entry = strtoupper(trim($entry));
    $known = cardapiMockKnownFamilies();

    $familyKey = null;
    if (preg_match('/^([A-Z]{2}_\d+)/', $entry, $m) === 1) {
        $familyKey = $m[1];
    } elseif (preg_match('/^ALT_[A-Z0-9]+_[A-Z]_([A-Z]{2})_(\d+)/', $entry, $m) === 1) {
        $familyKey = $m[1] . '_' . $m[2];
    }

    if (isset($known[$entry])) {
        return ['entry' => $entry] + $known[$entry];
    }
    if ($familyKey !== null && isset($known[$familyKey])) {
        return ['entry' => $entry] + $known[$familyKey];
    }
    if (preg_match(VALID_ENTRY_REGEX, $entry) === 1) {
        $familyId = (crc32($familyKey ?? $entry) % 9000) + 1000;
        return [
            'entry'    => $entry,
            'familyId' => $familyId,
            'name'     => ['en_US' => 'Card ' . $entry, 'fr_FR' => 'Carte ' . $entry],
        ];
    }

    return [
        'entry'    => $entry,
        'familyId' => null,
        'name'     => null,
    ];
}

function cardapiMockRequireAdminKey(): void
{
    $provided = cardapiMockHeader('X-Api-Key');
    $expected = cardapiMockAdminKey();
    if ($provided === '' || !hash_equals($expected, $provided)) {
        cardapiMockRespond(401, ['title' => 'Unauthorized', 'detail' => 'Invalid X-Api-Key.']);
    }
}

function cardapiMockJsonBody(): array
{
    $raw  = file_get_contents('php://input');
    $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    return is_array($data) ? $data : [];
}

function cardapiMockActor(): array
{
    $actor   = cardapiMockHeader('X-Actor');
    $actorId = cardapiMockHeader('X-Actor-Id');
    return [
        'actor'   => $actor !== '' ? $actor : 'local-admin',
        'actorId' => $actorId !== '' ? $actorId : null,
    ];
}

function cardapiMockApplyBanlistUpdate(array &$target, string $entityKey, array $body, array &$state): array
{
    $kind = (string) ($body['kind'] ?? '');
    if ($kind !== 'Banned' && $kind !== 'Suspended') {
        cardapiMockRespond(422, ['title' => 'Invalid kind', 'detail' => 'kind must be Banned or Suspended.']);
    }
    if ($kind === 'Banned' && !empty($target['allowBanned'])) {
        cardapiMockRespond(422, ['title' => 'Banned cards allowed', 'detail' => 'This format allows banned cards.']);
    }
    if ($kind === 'Suspended' && !empty($target['allowSuspended'])) {
        cardapiMockRespond(422, ['title' => 'Suspended cards allowed', 'detail' => 'This format allows suspended cards.']);
    }

    $add = array_values(array_unique(array_filter(
        array_map(static fn($e) => strtoupper(trim((string) $e)), (array) ($body['add'] ?? [])),
        static fn($e) => $e !== ''
    )));
    $remove = array_values(array_unique(array_filter(
        array_map(static fn($e) => strtoupper(trim((string) $e)), (array) ($body['remove'] ?? [])),
        static fn($e) => $e !== ''
    )));

    $invalid = array_values(array_filter($add, static fn($e) => preg_match(VALID_ENTRY_REGEX, $e) !== 1));
    if ($invalid !== []) {
        cardapiMockRespond(422, [
            'title'  => 'Invalid ban list entries',
            'detail' => 'Unknown card entries: ' . implode(', ', $invalid),
        ]);
    }

    $field     = $kind === 'Banned' ? 'banned' : 'suspended';
    $beforeObj = ['banned' => array_values($target['banned'] ?? []), 'suspended' => array_values($target['suspended'] ?? [])];

    $removeSet = array_flip($remove);
    $next      = array_values(array_filter($target[$field] ?? [], static fn($e) => !isset($removeSet[(string) $e])));
    foreach ($add as $entry) {
        if (!in_array($entry, $next, true)) {
            $next[] = $entry;
        }
    }
    $target[$field] = $next;

    $afterObj = ['banned' => array_values($target['banned'] ?? []), 'suspended' => array_values($target['suspended'] ?? [])];
    $changed  = $beforeObj !== $afterObj;
    if ($changed) {
        ['actor' => $actor, 'actorId' => $actorId] = cardapiMockActor();
        $reason = isset($body['reason']) && trim((string) $body['reason']) !== '' ? trim((string) $body['reason']) : null;
        $state['changes'][] = [
            'entityType' => 'banlist',
            'entityKey'  => $entityKey,
            'operation'  => 'update',
            'actor'      => $actor,
            'actorId'    => $actorId,
            'reason'     => $reason,
            'createdAt'  => gmdate('c'),
            'releaseId'  => null,
            'before'     => json_encode($beforeObj, JSON_UNESCAPED_SLASHES),
            'after'      => json_encode($afterObj, JSON_UNESCAPED_SLASHES),
        ];
        $state['publication']['upToDate'] = false;
        cardapiMockSaveState($state);
    }

    return $afterObj;
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path   = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

if (str_starts_with($path, '/api/admin/')) {
    cardapiMockRequireAdminKey();
}

$state = cardapiMockLoadState();

if ($method === 'GET' && ($path === '/healthz' || $path === '/health')) {
    cardapiMockRespond(200, ['ok' => true]);
}

if ($method === 'GET' && $path === '/api/formats') {
    cardapiMockRespond(200, [
        'banlistGroups' => $state['banlistGroups'],
        'formats'       => $state['formats'],
    ]);
}

if ($method === 'GET' && $path === '/api/formats/frontier/current-season') {
    foreach ($state['formats'] as $f) {
        if (($f['code'] ?? '') !== 'frontier') {
            continue;
        }
        $cur         = (string) ($f['currentSeason'] ?? '');
        $allowlistId = '';
        foreach ($f['seasons'] ?? [] as $s) {
            if (($s['code'] ?? '') === $cur) {
                $allowlistId = (string) ($s['allowlistId'] ?? '');
                break;
            }
        }
        cardapiMockRespond(200, ['season' => $cur, 'allowlistId' => $allowlistId]);
    }
    cardapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Frontier format not found.']);
}

if ($method === 'GET' && $path === '/api/admin/formats/publication') {
    cardapiMockRespond(200, $state['publication']);
}

if ($method === 'POST' && $path === '/api/admin/formats/publish') {
    if (!empty($state['publication']['upToDate'])) {
        cardapiMockRespond(200, [
            'version' => (int) ($state['publication']['version'] ?? 1),
            'changed' => false,
            'deckApi' => ['sent' => false],
        ]);
    }
    ['actor' => $actor] = cardapiMockActor();
    $version = (int) ($state['publication']['version'] ?? 0) + 1;
    $state['publication'] = [
        'published'   => true,
        'upToDate'    => true,
        'version'     => $version,
        'publishedAt' => gmdate('c'),
        'publishedBy' => $actor,
        'url'         => null,
    ];
    cardapiMockSaveState($state);
    cardapiMockRespond(200, [
        'version' => $version,
        'changed' => true,
        'deckApi' => ['sent' => true, 'status' => 200, 'message' => 'mock'],
    ]);
}

if ($method === 'GET' && $path === '/api/admin/formats/banlist-entries') {
    $raw     = (string) ($_GET['entries'] ?? '');
    $entries = array_values(array_unique(array_filter(array_map('trim', explode(',', $raw)), static fn($e) => $e !== '')));
    cardapiMockRespond(200, array_map('cardapiMockResolveEntry', $entries));
}

if ($method === 'POST' && preg_match('#^/api/admin/banlist-groups/([^/]+)/banlist$#', $path, $m) === 1) {
    $code = rawurldecode($m[1]);
    $body = cardapiMockJsonBody();
    foreach ($state['banlistGroups'] as $idx => $g) {
        if (($g['code'] ?? '') === $code) {
            $result = cardapiMockApplyBanlistUpdate($state['banlistGroups'][$idx], 'group:' . $code, $body, $state);
            cardapiMockRespond(200, $result);
        }
    }
    cardapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Unknown banlist group: ' . $code]);
}

if ($method === 'POST' && preg_match('#^/api/admin/formats/([^/]+)/banlist$#', $path, $m) === 1) {
    $code   = rawurldecode($m[1]);
    $body   = cardapiMockJsonBody();
    $season = isset($body['season']) && $body['season'] !== null && $body['season'] !== '' ? (string) $body['season'] : null;
    foreach ($state['formats'] as $fIdx => $f) {
        if (($f['code'] ?? '') !== $code) {
            continue;
        }
        if ($season === null) {
            $result = cardapiMockApplyBanlistUpdate($state['formats'][$fIdx], $code, $body, $state);
            cardapiMockRespond(200, $result);
        }
        foreach ($f['seasons'] ?? [] as $sIdx => $s) {
            if (($s['code'] ?? '') === $season) {
                $target                   = &$state['formats'][$fIdx]['seasons'][$sIdx];
                $target['allowBanned']    = !empty($f['allowBanned']);
                $target['allowSuspended'] = !empty($f['allowSuspended']);
                $result                   = cardapiMockApplyBanlistUpdate($target, $code . ':' . $season, $body, $state);
                cardapiMockRespond(200, $result);
            }
        }
        cardapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Unknown season: ' . $season]);
    }
    cardapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Unknown format: ' . $code]);
}

if ($method === 'GET' && $path === '/api/admin/changes') {
    $entityType = isset($_GET['entityType']) ? trim((string) $_GET['entityType']) : '';
    $entityKey  = isset($_GET['entityKey']) ? trim((string) $_GET['entityKey']) : '';
    $items      = array_values(array_filter(
        $state['changes'] ?? [],
        static function (array $c) use ($entityType, $entityKey): bool {
            if ($entityType !== '' && (string) ($c['entityType'] ?? '') !== $entityType) {
                return false;
            }
            if ($entityKey !== '' && (string) ($c['entityKey'] ?? '') !== $entityKey) {
                return false;
            }
            return true;
        }
    ));
    $items = array_reverse($items);
    cardapiMockRespond(200, ['items' => $items]);
}

if ($method === 'GET' && $path === '/api/admin/allowlists') {
    cardapiMockRespond(200, $state['allowlists'] ?? []);
}

if ($method === 'POST' && preg_match('#^/api/admin/formats/([^/]+)/seasons/([^/]+)/activate$#', $path, $m) === 1) {
    $formatCode = rawurldecode($m[1]);
    $seasonCode = rawurldecode($m[2]);
    foreach ($state['formats'] as $fIdx => $f) {
        if (($f['code'] ?? '') !== $formatCode) {
            continue;
        }
        foreach ($f['seasons'] ?? [] as $s) {
            if (($s['code'] ?? '') !== $seasonCode) {
                continue;
            }
            $prevSeason = (string) ($f['currentSeason'] ?? '');
            $allowlist  = (string) ($s['allowlistId'] ?? '');
            $state['formats'][$fIdx]['currentSeason'] = $seasonCode;
            $state['publication']['upToDate']         = false;
            ['actor' => $actor, 'actorId' => $actorId] = cardapiMockActor();
            $state['changes'][] = [
                'entityType' => 'formatSeason',
                'entityKey'  => $formatCode . ':' . $seasonCode,
                'operation'  => 'update',
                'actor'      => $actor,
                'actorId'    => $actorId,
                'reason'     => 'Activated season ' . $seasonCode,
                'createdAt'  => gmdate('c'),
                'releaseId'  => null,
                'before'     => json_encode(['currentSeason' => $prevSeason], JSON_UNESCAPED_SLASHES),
                'after'      => json_encode(['currentSeason' => $seasonCode], JSON_UNESCAPED_SLASHES),
            ];
            cardapiMockSaveState($state);
            cardapiMockRespond(200, [
                'season'      => $seasonCode,
                'allowlistId' => $allowlist,
                'deckApi'     => ['sent' => true, 'status' => 200],
            ]);
        }
        cardapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Unknown season: ' . $seasonCode]);
    }
    cardapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Unknown format: ' . $formatCode]);
}

if ($method === 'GET' && $path === '/api/admin/deckfmt/plan') {
    cardapiMockRespond(200, ['kind' => 'none', 'version' => 2, 'revision' => 1, 'errors' => []]);
}

if ($method === 'GET' && $path === '/api/admin/deckfmt/publication') {
    cardapiMockRespond(200, [
        'upToDate'    => true,
        'publishedAt' => $state['publication']['publishedAt'] ?? gmdate('c'),
        'manifestUrl' => null,
        'unpublished' => [],
    ]);
}

if ($method === 'POST' && $path === '/api/admin/deckfmt/publish') {
    cardapiMockRespond(200, [
        'kind'        => 'none',
        'created'     => null,
        'manifest'    => ['latest' => 2, 'versions' => [[], []]],
        'manifestUrl' => null,
    ]);
}

cardapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Route not found in cardapi-mock.']);
