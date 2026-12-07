<?php
declare(strict_types=1);

/**
 * Lightweight PHP mock of GameApi for local testing of:
 *   - Website /pages/tournaments, /pages/tournament?id=..., and Admin > Tournaments / Players
 *   - DeckApi GET /api/tournament-decks sync (optional bonus integration)
 *
 * State is persisted in JSON at GAMEAPI_MOCK_STATE (default /tmp/gameapi-mock-state.json).
 * Run with: php -S 0.0.0.0:8080 /app/server.php
 */

header('Content-Type: application/json; charset=utf-8');

/* ── Config & helpers ─────────────────────────────────────────────────────── */

function gameapiMockRespond(int $status, mixed $body): never
{
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

function gameapiMockHeader(string $name): string
{
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    return isset($_SERVER[$serverKey]) ? trim((string) $_SERVER[$serverKey]) : '';
}

function gameapiMockBearerToken(): string
{
    $auth = gameapiMockHeader('Authorization');
    if ($auth === '' && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $auth = trim((string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
    }
    if (preg_match('/^Bearer\s+(.+)$/i', $auth, $m) === 1) {
        return trim($m[1]);
    }
    return '';
}

function gameapiMockRequireAnyBearer(): string
{
    $token = gameapiMockBearerToken();
    if ($token === '') {
        gameapiMockRespond(401, ['title' => 'Unauthorized', 'detail' => 'Missing Bearer token.']);
    }
    return $token;
}

function gameapiMockAdjustmentKey(): string
{
    $env = getenv('GAMEAPI_ADJUSTMENT_KEY');
    return is_string($env) && $env !== '' ? $env : 'dev-adjustment-key';
}

function gameapiMockDeckApiKey(): string
{
    $env = getenv('GAMEAPI_DECKAPI_KEY');
    return is_string($env) && $env !== '' ? $env : 'dev-deckapi-key';
}

function gameapiMockRequireKey(string $expected, bool $allowXApiKey = false): void
{
    $provided = gameapiMockBearerToken();
    if ($provided === '' && $allowXApiKey) {
        $provided = gameapiMockHeader('X-Api-Key');
    }
    if ($provided === '' || !hash_equals($expected, $provided)) {
        gameapiMockRespond(401, ['title' => 'Unauthorized', 'detail' => 'Invalid API key.']);
    }
}

function gameapiMockJsonBody(): array
{
    $raw  = file_get_contents('php://input');
    $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    return is_array($data) ? $data : [];
}

function gameapiMockStatePath(): string
{
    $env = getenv('GAMEAPI_MOCK_STATE');
    return is_string($env) && $env !== '' ? $env : sys_get_temp_dir() . '/gameapi-mock-state.json';
}

/* ── Deckfmt v2 encoder (inverse of features/tournaments/inc/Deckfmt) ─────── */

final class GameApiMockBitWriter
{
    /** @var int[] */
    private array $bits = [];

    public function write(int $value, int $bitCount): void
    {
        for ($i = $bitCount - 1; $i >= 0; $i--) {
            $this->bits[] = ($value >> $i) & 1;
        }
    }

    public function toBytes(): string
    {
        $total = count($this->bits);
        $bytes = '';
        for ($i = 0; $i < $total; $i += 8) {
            $byte = 0;
            for ($b = 0; $b < 8; $b++) {
                $bit  = ($i + $b < $total) ? $this->bits[$i + $b] : 0;
                $byte = ($byte << 1) | $bit;
            }
            $bytes .= chr($byte);
        }
        return $bytes;
    }
}

function gameapiMockDeckfmtV2Tables(): array
{
    return [
        'sets' => [
            'COREKS' => ['id' => 1,  'numberInFactionBits' => 6, 'legacyRarityBits' => true],
            'CORE'   => ['id' => 2,  'numberInFactionBits' => 6, 'legacyRarityBits' => true],
            'ALIZE'  => ['id' => 3,  'numberInFactionBits' => 6, 'legacyRarityBits' => true],
            'BISE'   => ['id' => 4,  'numberInFactionBits' => 7, 'legacyRarityBits' => true],
            'CYCLONE'=> ['id' => 8,  'numberInFactionBits' => 7, 'legacyRarityBits' => true],
            'DUSTER' => ['id' => 9,  'numberInFactionBits' => 7, 'legacyRarityBits' => false],
            'EOLE'   => ['id' => 13, 'numberInFactionBits' => 7, 'legacyRarityBits' => false],
            'FUGUE'  => ['id' => 15, 'numberInFactionBits' => 8, 'legacyRarityBits' => false],
            'MUSUBI' => ['id' => 17, 'numberInFactionBits' => 7, 'legacyRarityBits' => false],
        ],
        'products' => ['B' => null, 'P' => 1, 'A' => 2],
        'factions' => ['AX' => 1, 'BR' => 2, 'LY' => 3, 'MU' => 4, 'OR' => 5, 'YZ' => 6, 'NE' => 7],
        'rarities' => ['C' => 0, 'R1' => 1, 'R2' => 2, 'U' => 3, 'E' => 4],
    ];
}

/**
 * Encode a list of ['qty' => int, 'ref' => string] (or [int, string]) into a Deckfmt v2 base64url string.
 *
 * @param array<int, array{qty: int, ref: string}|array{0: int, 1: string}> $entries
 */
function gameapiMockEncodeDeckfmtV2(array $entries): string
{
    $tables = gameapiMockDeckfmtV2Tables();
    $groupsBySet = [];

    foreach ($entries as $entry) {
        $qty = (int) ($entry['qty'] ?? $entry[0] ?? 1);
        $ref = strtoupper(trim((string) ($entry['ref'] ?? $entry[1] ?? '')));
        if ($qty <= 0 || $ref === '') {
            continue;
        }
        $parts = explode('_', $ref);
        // Expected: ALT_<SET>_<PROD>_<FACTION>_<NUM>_<RARITY>[_<INSTANCE>]
        if (count($parts) < 6 || $parts[0] !== 'ALT') {
            throw new InvalidArgumentException("Invalid card reference for Deckfmt: {$ref}");
        }
        [$_, $setCode, $productCode, $factionCode, $numStr, $rarityCode] = $parts;
        $instanceStr = $parts[6] ?? null;

        if (!isset($tables['sets'][$setCode])) {
            throw new InvalidArgumentException("Unsupported Deckfmt set: {$setCode}");
        }
        if (!array_key_exists($productCode, $tables['products'])) {
            throw new InvalidArgumentException("Unsupported Deckfmt product: {$productCode}");
        }
        if (!isset($tables['factions'][$factionCode])) {
            throw new InvalidArgumentException("Unsupported Deckfmt faction: {$factionCode}");
        }
        if (!isset($tables['rarities'][$rarityCode])) {
            throw new InvalidArgumentException("Unsupported Deckfmt rarity: {$rarityCode}");
        }

        $setInfo  = $tables['sets'][$setCode];
        $instance = null;
        if ($instanceStr !== null && $instanceStr !== '') {
            $instance = ($instanceStr === 'XXX') ? 0 : (int) $instanceStr;
        }

        $groupsBySet[$setInfo['id']][] = [
            'qty'             => $qty,
            'setInfo'         => $setInfo,
            'productId'       => $tables['products'][$productCode],
            'factionId'       => $tables['factions'][$factionCode],
            'numberInFaction' => (int) ltrim($numStr, '0') ?: (int) $numStr,
            'rarityId'        => $tables['rarities'][$rarityCode],
            'instance'        => $instance,
        ];
    }

    // Split any set group larger than 63 entries (6-bit count limit).
    $chunks = [];
    foreach ($groupsBySet as $setId => $cards) {
        foreach (array_chunk($cards, 63) as $chunk) {
            $chunks[] = ['setId' => (int) $setId, 'cards' => $chunk];
        }
    }

    $writer = new GameApiMockBitWriter();
    $writer->write(2, 4);               // version 2
    $writer->write(count($chunks), 8);  // groupsCount

    foreach ($chunks as $chunk) {
        $writer->write($chunk['setId'], 8);
        $writer->write(count($chunk['cards']), 6);

        foreach ($chunk['cards'] as $c) {
            $qty = $c['qty'];
            if ($qty >= 1 && $qty <= 3) {
                $writer->write($qty, 2);
            } else {
                $writer->write(0, 2);
                $writer->write(max(0, min(63, $qty - 3)), 6);
            }

            if ($c['productId'] === null) {
                $writer->write(1, 1);
            } else {
                $writer->write(0, 1);
                $writer->write((int) $c['productId'], 2);
            }

            $writer->write((int) $c['factionId'], 3);
            $writer->write((int) $c['numberInFaction'], (int) $c['setInfo']['numberInFactionBits']);
            $writer->write((int) $c['rarityId'], $c['setInfo']['legacyRarityBits'] ? 2 : 3);

            // v2: instanceNumberAppliesToAllRarities = true
            if ($c['instance'] !== null) {
                $writer->write(1, 1);
                $writer->write((int) $c['instance'], 16);
            } else {
                $writer->write(0, 1);
            }
        }
    }

    return rtrim(strtr(base64_encode($writer->toBytes()), '+/', '-_'), '=');
}

/* ── Seed data builder ────────────────────────────────────────────────────── */

function gameapiMockUniqueRef(string $faction, string $mode): string
{
    // Verified in-faction uniques (<= 65535 for Deckfmt 16-bit instance encoding).
    // Frontier entries are drawn from CardsData frontier.s01.json (`included_refs`).
    $frontier = [
        'AX' => 'ALT_ALIZE_B_AX_33_U_15247',
        'BR' => 'ALT_ALIZE_B_BR_33_U_14876',
        'LY' => 'ALT_ALIZE_B_LY_33_U_18067',
        'MU' => 'ALT_ALIZE_B_MU_33_U_13853',
        'OR' => 'ALT_ALIZE_B_OR_33_U_6952',
        'YZ' => 'ALT_ALIZE_B_YZ_33_U_16700',
    ];
    $standard = [
        'AX' => 'ALT_CORE_B_AX_04_U_3463',
        'BR' => 'ALT_CORE_B_BR_04_U_134',
        'LY' => 'ALT_CORE_B_LY_04_U_7040',
        'MU' => 'ALT_CORE_B_MU_04_U_3503',
        'OR' => 'ALT_CORE_B_OR_04_U_1625',
        'YZ' => 'ALT_CORE_B_YZ_04_U_4885',
    ];
    if ($mode === 'FRONTIER') {
        return $frontier[$faction] ?? "ALT_ALIZE_B_{$faction}_33_U_1";
    }
    return $standard[$faction] ?? "ALT_CORE_B_{$faction}_04_U_1";
}

function gameapiMockBuildFactionDeck(string $faction, string $heroRef, string $mode, int $variant = 0): string
{
    $entries = [[1, $heroRef]];

    // Real CORE card numbers (04..20), avoiding higher slots that may be banned/suspended.
    $slots = [4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16];
    // Real ALIZE card numbers (33..45 exist as both C and R1 across all 6 factions).
    $alizeSlots = [33, 34, 35];
    if ($variant === 1) {
        $slots = [4, 5, 7, 8, 9, 10, 11, 12, 13, 14, 15, 17, 18];
        $alizeSlots = [33, 36, 37];
    } elseif ($variant === 2) {
        $slots = [5, 6, 7, 8, 10, 11, 12, 13, 14, 15, 16, 19, 20];
        $alizeSlots = [33, 38, 39];
    }

    $upperMode = strtoupper($mode);
    if ($upperMode === 'SINGLETON') {
        // 39 distinct cards (13 CORE C + 13 CORE R1 + 13 ALIZE C using valid 33..45 numbers)
        for ($i = 0; $i < 13; $i++) {
            $coreNum  = str_pad((string) (4 + $i), 2, '0', STR_PAD_LEFT);
            $alizeNum = str_pad((string) (33 + $i), 2, '0', STR_PAD_LEFT);
            $entries[] = [1, "ALT_CORE_B_{$faction}_{$coreNum}_C"];
            $entries[] = [1, "ALT_CORE_B_{$faction}_{$coreNum}_R1"];
            $entries[] = [1, "ALT_ALIZE_B_{$faction}_{$alizeNum}_C"];
        }
        return gameapiMockEncodeDeckfmtV2($entries);
    }

    // Standard / Frontier / No Unique / Sealed: 13 x 3 = 39 cards (+ 1 hero = 40)
    foreach ($slots as $idx => $n) {
        $num = str_pad((string) $n, 2, '0', STR_PAD_LEFT);
        if ($upperMode === 'STANDARD' && $idx === 0) {
            // Include 1 in-faction CORE Unique + 2 Commons of the same family to showcase <ac-unique-card>
            $entries[] = [1, gameapiMockUniqueRef($faction, 'STANDARD')];
            $entries[] = [2, "ALT_CORE_B_{$faction}_04_C"];
            continue;
        }
        if ($upperMode === 'FRONTIER' && $idx >= 10) {
            $alizeNum = str_pad((string) $alizeSlots[$idx - 10], 2, '0', STR_PAD_LEFT);
            if ($idx === 10) {
                // Include 1 Frontier-legal in-faction ALIZE Unique + 2 Commons of the same family
                $entries[] = [1, gameapiMockUniqueRef($faction, 'FRONTIER')];
                $entries[] = [2, "ALT_ALIZE_B_{$faction}_{$alizeNum}_C"];
                continue;
            }
            $rarity = ($idx % 3 === 1) ? 'R1' : 'C';
            $entries[] = [3, "ALT_ALIZE_B_{$faction}_{$alizeNum}_{$rarity}"];
            continue;
        }
        $rarity = ($idx % 3 === 1) ? 'R1' : 'C';
        $entries[] = [3, "ALT_CORE_B_{$faction}_{$num}_{$rarity}"];
    }

    return gameapiMockEncodeDeckfmtV2($entries);
}

function gameapiMockHeroCatalog(): array
{
    return [
        ['faction' => 'AX', 'hero' => 'ALT_CORE_B_AX_01_C'], // Sierra & Oddball
        ['faction' => 'AX', 'hero' => 'ALT_CORE_B_AX_02_C'], // Treyst & Rossum
        ['faction' => 'AX', 'hero' => 'ALT_CORE_B_AX_03_C'], // Subhash & Marmo
        ['faction' => 'BR', 'hero' => 'ALT_CORE_B_BR_01_C'], // Kojo & Booda
        ['faction' => 'BR', 'hero' => 'ALT_CORE_B_BR_02_C'], // Atsadi & Surge
        ['faction' => 'BR', 'hero' => 'ALT_CORE_B_BR_03_C'], // Basira & Kaizaimon
        ['faction' => 'LY', 'hero' => 'ALT_CORE_B_LY_01_C'], // Nevenka & Blotch
        ['faction' => 'LY', 'hero' => 'ALT_CORE_B_LY_02_C'], // Auraq & Kibble
        ['faction' => 'LY', 'hero' => 'ALT_CORE_B_LY_03_C'], // Fen & Crowbar
        ['faction' => 'MU', 'hero' => 'ALT_CORE_B_MU_01_C'], // Teija & Nauraa
        ['faction' => 'MU', 'hero' => 'ALT_CORE_B_MU_02_C'], // Arjun & Spike
        ['faction' => 'MU', 'hero' => 'ALT_CORE_B_MU_03_C'], // Rin & Orchid
        ['faction' => 'OR', 'hero' => 'ALT_CORE_B_OR_01_C'], // Sigismar & Wingspan
        ['faction' => 'OR', 'hero' => 'ALT_CORE_B_OR_02_C'], // Waru & Mack
        ['faction' => 'OR', 'hero' => 'ALT_CORE_B_OR_03_C'], // Gulrang & Tocsin
        ['faction' => 'YZ', 'hero' => 'ALT_CORE_B_YZ_01_C'], // Akesha & Taru
        ['faction' => 'YZ', 'hero' => 'ALT_CORE_B_YZ_02_C'], // Afanas & Senka
        ['faction' => 'YZ', 'hero' => 'ALT_CORE_B_YZ_03_C'], // Lindiwe & Maw
    ];
}

function gameapiMockMakePlayer(
    string $bgaUserId,
    string $bgaName,
    string $faction,
    string $hero,
    array $decks,
    int $wins,
    int $losses,
    ?string $reunionUserId = null,
    ?string $pseudo = null,
    int $winsAdj = 0,
    int $lossesAdj = 0,
    ?string $adjNote = null
): array {
    return [
        'bgaUserId'             => $bgaUserId,
        'bgaName'               => $bgaName,
        'reunionUserId'         => $reunionUserId,
        'pseudo'                => $pseudo,
        'faction'               => $faction,
        'hero'                  => $hero,
        'mainDeck'              => $decks[0]['deck'] ?? null,
        'decks'                 => $decks,
        'decksPlayed'           => count($decks),
        'wins'                  => $wins,
        'losses'                => $losses,
        'adminWinsAdjustment'   => $winsAdj,
        'adminLossesAdjustment' => $lossesAdj,
        'adminAdjustmentNote'   => $adjNote,
    ];
}

function gameapiMockDefaultState(): array
{
    $now = time();
    $ts  = static fn(int $hoursAgo): string => gmdate('Y-m-d\TH:i:s\Z', $now - $hoursAgo * 3600);

    $aliceId = '11111111-1111-1111-1111-111111111111';
    $bobId   = '22222222-2222-2222-2222-222222222222';
    $heroes  = gameapiMockHeroCatalog();

    $specs = [
        [910001, 'ReUnion Frontier Open #14',      'FRONTIER',  128, 384,  4],
        [910002, 'Grand Prix Standard Paris',      'STANDARD',  112, 336,  9],
        [910003, 'French League — No Unique',      'NO_UNIQUE',  86, 258, 16],
        [910004, 'BGA Singleton Masters',          'SINGLETON',  64, 192, 24],
        [910005, 'Eole Launch Sealed Cup',         'SEALED',     52, 156, 32],
        [910006, 'Weekend Frontier Clash #9',      'FRONTIER',   48, 144, 48],
        [910007, 'Standard Evening Swiss',         'STANDARD',   36, 108, 60],
        [910008, 'Tumult No-Unique Invitational',  'NO_UNIQUE',  32,  96, 72],
        [910009, 'Frontier Midweek Series #22',    'FRONTIER',   28,  84, 84],
        [910010, 'Community Singleton Night',      'SINGLETON',  25,  75, 96],
        [910011, 'Standard Ladder Qualifier',      'STANDARD',   24,  72, 110],
        [910012, 'Frontier Rookies Cup',           'FRONTIER',   22,  66, 125],
        [910013, 'No Unique Tuesday Arena',        'NO_UNIQUE',  20,  60, 140],
        [910014, 'Sealed Gauntlet #4',             'SEALED',     18,  54, 160],
        [910015, 'Frontier Bo1 Sprint',            'FRONTIER',   16,  48, 180],
        [910016, 'Standard Brewers Cup',           'STANDARD',   16,  48, 200],
        [910017, 'Singleton Sunday Cup',           'SINGLETON',  14,  42, 220],
        [910018, 'Frontier Swiss #13',             'FRONTIER',  104, 312, 240],
        [910019, 'Standard Championship Qualifier', 'STANDARD',   72, 216, 265],
        [910020, 'No Unique Grand Melee',          'NO_UNIQUE',  54, 162, 290],
        [910021, 'Frontier Late Night #8',         'FRONTIER',   26,  78, 320],
        [910022, 'Sealed Practice Pod',            'SEALED',     12,  36, 350],
        [910023, 'Standard Mini Swiss',            'STANDARD',   12,  36, 380],
        [910024, 'Frontier Trial #1',              'FRONTIER',   10,  30, 410],
    ];

    $tournaments = [];
    $playersByTournament = [];
    $deckLog = [];

    foreach ($specs as [$tid, $name, $mode, $totalPlayers, $totalGames, $hoursAgo]) {
        $lastGameAt = $ts($hoursAgo);
        $tournaments[] = [
            'tournamentParentId'   => $tid,
            'tournamentParentName' => $name,
            'totalPlayers'         => $totalPlayers,
            'totalGames'           => $totalGames,
            'mode'                 => $mode,
            'lastGameAt'           => $lastGameAt,
        ];

        $roster = [];
        if ($tid === 910001) {
            // Flagship tournament with >6 heroes, multi-variant decks, empty deck edge case, and pre-applied admin adjustment.
            $roster[] = gameapiMockMakePlayer(
                'bga-910001-01',
                'Alice_BGA',
                'AX',
                'ALT_CORE_B_AX_01_C',
                [
                    ['deck' => gameapiMockBuildFactionDeck('AX', 'ALT_CORE_B_AX_01_C', $mode, 0), 'games' => 5, 'wins' => 5, 'losses' => 0, 'lastPlayedAt' => $ts($hoursAgo)],
                    ['deck' => gameapiMockBuildFactionDeck('AX', 'ALT_CORE_B_AX_01_C', $mode, 1), 'games' => 3, 'wins' => 2, 'losses' => 1, 'lastPlayedAt' => $ts($hoursAgo + 1)],
                ],
                7,
                1,
                $aliceId,
                'alice'
            );
            $roster[] = gameapiMockMakePlayer(
                'bga-910001-02',
                'Bob_BGA',
                'OR',
                'ALT_CORE_B_OR_01_C',
                [
                    ['deck' => gameapiMockBuildFactionDeck('OR', 'ALT_CORE_B_OR_01_C', $mode, 0), 'games' => 4, 'wins' => 3, 'losses' => 1, 'lastPlayedAt' => $ts($hoursAgo)],
                    ['deck' => gameapiMockBuildFactionDeck('OR', 'ALT_CORE_B_OR_01_C', $mode, 2), 'games' => 3, 'wins' => 2, 'losses' => 1, 'lastPlayedAt' => $ts($hoursAgo + 2)],
                ],
                5,
                2,
                $bobId,
                'bob',
                1,
                -1,
                'Round 3 disconnect ruling'
            );
            $roster[] = gameapiMockMakePlayer(
                'bga-910001-03',
                'Kaelith',
                'LY',
                'ALT_CORE_B_LY_01_C',
                [
                    ['deck' => gameapiMockBuildFactionDeck('LY', 'ALT_CORE_B_LY_01_C', $mode, 0), 'games' => 7, 'wins' => 5, 'losses' => 2, 'lastPlayedAt' => $ts($hoursAgo + 1)],
                ],
                5,
                2
            );
            $roster[] = gameapiMockMakePlayer(
                'bga-910001-04',
                'Mordecai',
                'MU',
                'ALT_CORE_B_MU_01_C',
                [
                    ['deck' => gameapiMockBuildFactionDeck('MU', 'ALT_CORE_B_MU_01_C', $mode, 0), 'games' => 6, 'wins' => 4, 'losses' => 2, 'lastPlayedAt' => $ts($hoursAgo + 2)],
                ],
                4,
                2
            );
            $roster[] = gameapiMockMakePlayer(
                'bga-910001-05',
                'SorenV',
                'BR',
                'ALT_CORE_B_BR_01_C',
                [
                    ['deck' => gameapiMockBuildFactionDeck('BR', 'ALT_CORE_B_BR_01_C', $mode, 0), 'games' => 6, 'wins' => 4, 'losses' => 2, 'lastPlayedAt' => $ts($hoursAgo + 2)],
                ],
                4,
                2
            );
            $roster[] = gameapiMockMakePlayer(
                'bga-910001-06',
                'Vespera',
                'YZ',
                'ALT_CORE_B_YZ_01_C',
                [
                    ['deck' => gameapiMockBuildFactionDeck('YZ', 'ALT_CORE_B_YZ_01_C', $mode, 0), 'games' => 6, 'wins' => 3, 'losses' => 3, 'lastPlayedAt' => $ts($hoursAgo + 3)],
                ],
                3,
                3
            );
            $roster[] = gameapiMockMakePlayer(
                'bga-910001-07',
                'Talen_99',
                'AX',
                'ALT_CORE_B_AX_02_C',
                [
                    ['deck' => gameapiMockBuildFactionDeck('AX', 'ALT_CORE_B_AX_02_C', $mode, 1), 'games' => 5, 'wins' => 3, 'losses' => 2, 'lastPlayedAt' => $ts($hoursAgo + 3)],
                ],
                3,
                2
            );
            $roster[] = gameapiMockMakePlayer(
                'bga-910001-08',
                'Nyxia',
                'BR',
                'ALT_CORE_B_BR_02_C',
                [
                    ['deck' => gameapiMockBuildFactionDeck('BR', 'ALT_CORE_B_BR_02_C', $mode, 1), 'games' => 5, 'wins' => 2, 'losses' => 3, 'lastPlayedAt' => $ts($hoursAgo + 4)],
                ],
                2,
                3
            );
            $roster[] = gameapiMockMakePlayer(
                'bga-910001-09',
                'Elowen',
                'MU',
                'ALT_CORE_B_MU_02_C',
                [
                    ['deck' => gameapiMockBuildFactionDeck('MU', 'ALT_CORE_B_MU_02_C', $mode, 1), 'games' => 5, 'wins' => 2, 'losses' => 3, 'lastPlayedAt' => $ts($hoursAgo + 4)],
                ],
                2,
                3
            );
            $roster[] = gameapiMockMakePlayer(
                'bga-910001-10',
                'Dorian_NoDeck',
                'YZ',
                'ALT_CORE_B_YZ_02_C',
                [],
                1,
                4
            );
        } else {
            $count = 8;
            $names = ['Alice_BGA', 'Bob_BGA', 'Lyra', 'Kael', 'Mira', 'Orin', 'Zara', 'Theo'];
            for ($i = 0; $i < $count; $i++) {
                $h = $heroes[($tid + $i) % count($heroes)];
                $variant = $i % 3;
                $wins = max(1, 6 - intdiv($i, 2));
                $losses = $i === 0 ? 1 : 1 + ($i % 4);
                $games = $wins + $losses;
                $reunionId = $i === 0 ? $aliceId : ($i === 1 ? $bobId : null);
                $pseudo = $i === 0 ? 'alice' : ($i === 1 ? 'bob' : null);

                $decks = [[
                    'deck'         => gameapiMockBuildFactionDeck($h['faction'], $h['hero'], $mode, $variant),
                    'games'        => $games,
                    'wins'         => $wins,
                    'losses'       => $losses,
                    'lastPlayedAt' => $ts($hoursAgo + $i),
                ]];
                if ($i === 1 && $tid === 910002) {
                    $decks[] = [
                        'deck'         => gameapiMockBuildFactionDeck($h['faction'], $h['hero'], $mode, 2),
                        'games'        => 2,
                        'wins'         => 1,
                        'losses'       => 1,
                        'lastPlayedAt' => $ts($hoursAgo + 2),
                    ];
                }

                $roster[] = gameapiMockMakePlayer(
                    "bga-{$tid}-" . str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT),
                    $names[$i] . ($i >= 2 ? '_' . ($tid % 100) : ''),
                    $h['faction'],
                    $h['hero'],
                    $decks,
                    $wins,
                    $losses,
                    $reunionId,
                    $pseudo
                );
            }
        }

        $playersByTournament[(string) $tid] = $roster;

        // Populate append-only log for GET /api/tournament-decks (subset + linked accounts)
        if ($tid <= 910005) {
            foreach ($roster as $p) {
                if (empty($p['decks'])) {
                    continue;
                }
                $deckLog[] = [
                    'tournamentParentId' => $tid,
                    'tournamentName'     => $name,
                    'mode'               => $mode,
                    'bgaUserId'          => $p['bgaUserId'],
                    'reunionUserId'      => $p['reunionUserId'],
                    'pseudo'             => $p['pseudo'],
                    'decks'              => array_map(
                        static fn(array $d): array => [
                            'deck'         => $d['deck'],
                            'games'        => (int) $d['games'],
                            'wins'         => (int) ($d['wins'] ?? 0),
                            'losses'       => (int) ($d['losses'] ?? 0),
                            'lastPlayedAt' => $d['lastPlayedAt'] ?? $lastGameAt,
                        ],
                        $p['decks']
                    ),
                    'computedAt'         => $lastGameAt,
                ];
            }
        }
    }

    return [
        'seedVersion'         => 2,
        'tournaments'         => $tournaments,
        'playersByTournament' => $playersByTournament,
        'tournamentDecksLog'  => $deckLog,
    ];
}

function gameapiMockSaveState(array $state): void
{
    $path = gameapiMockStatePath();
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

function gameapiMockLoadState(): array
{
    $path = gameapiMockStatePath();
    if (!is_file($path)) {
        $state = gameapiMockDefaultState();
        gameapiMockSaveState($state);
        return $state;
    }
    $raw  = file_get_contents($path);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data) || (int) ($data['seedVersion'] ?? 0) < 2) {
        $state = gameapiMockDefaultState();
        gameapiMockSaveState($state);
        return $state;
    }
    return $data;
}

function gameapiMockPublicPlayer(array $p): array
{
    return [
        'bgaUserId'             => $p['bgaUserId'],
        'bgaName'               => $p['bgaName'],
        'faction'               => $p['faction'],
        'hero'                  => $p['hero'],
        'mainDeck'              => $p['mainDeck'],
        'decks'                 => array_map(
            static fn(array $d): array => [
                'deck'  => $d['deck'],
                'games' => (int) $d['games'],
            ],
            (array) ($p['decks'] ?? [])
        ),
        'decksPlayed'           => (int) ($p['decksPlayed'] ?? count((array) ($p['decks'] ?? []))),
        'wins'                  => (int) $p['wins'],
        'losses'                => (int) $p['losses'],
        'adminWinsAdjustment'   => (int) ($p['adminWinsAdjustment'] ?? 0),
        'adminLossesAdjustment' => (int) ($p['adminLossesAdjustment'] ?? 0),
        'adminAdjustmentNote'   => $p['adminAdjustmentNote'] ?? null,
    ];
}

/* ── Router ───────────────────────────────────────────────────────────────── */

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$uri    = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path   = (string) parse_url($uri, PHP_URL_PATH);

if ($method === 'GET' && ($path === '/healthz' || $path === '/health')) {
    gameapiMockRespond(200, ['ok' => true]);
}

if ($method === 'POST' && $path === '/api/admin/mock/reset') {
    gameapiMockRequireKey(gameapiMockAdjustmentKey(), true);
    $state = gameapiMockDefaultState();
    gameapiMockSaveState($state);
    gameapiMockRespond(200, ['reset' => true, 'seedVersion' => $state['seedVersion']]);
}

$state = gameapiMockLoadState();

if ($method === 'GET' && $path === '/api/tournaments/modes') {
    gameapiMockRequireAnyBearer();
    $modes = [];
    foreach ($state['tournaments'] ?? [] as $t) {
        $m = (string) ($t['mode'] ?? '');
        if ($m !== '' && !in_array($m, $modes, true)) {
            $modes[] = $m;
        }
    }
    gameapiMockRespond(200, ['modes' => $modes]);
}

if ($method === 'GET' && $path === '/api/tournaments') {
    gameapiMockRequireAnyBearer();
    $modeFilter       = strtoupper(trim((string) ($_GET['mode'] ?? '')));
    $minPlayers       = max(0, (int) ($_GET['minPlayers'] ?? 0));
    $parentIdFilter   = trim((string) ($_GET['tournamentParentId'] ?? ''));
    $page             = max(1, (int) ($_GET['page'] ?? 1));
    $pageSize         = max(1, min(100, (int) ($_GET['pageSize'] ?? 20)));

    $filtered = array_values(array_filter(
        $state['tournaments'] ?? [],
        static function (array $t) use ($modeFilter, $minPlayers, $parentIdFilter): bool {
            if ($parentIdFilter !== '' && (string) ($t['tournamentParentId'] ?? '') !== $parentIdFilter) {
                return false;
            }
            if ($modeFilter !== '' && strtoupper((string) ($t['mode'] ?? '')) !== $modeFilter) {
                return false;
            }
            if ($minPlayers > 0 && (int) ($t['totalPlayers'] ?? 0) < $minPlayers) {
                return false;
            }
            return true;
        }
    ));

    usort(
        $filtered,
        static fn(array $a, array $b): int => strcmp((string) ($b['lastGameAt'] ?? ''), (string) ($a['lastGameAt'] ?? ''))
    );

    $totalCount = count($filtered);
    $offset     = ($page - 1) * $pageSize;
    $slice      = array_slice($filtered, $offset, $pageSize);

    gameapiMockRespond(200, [
        'tournaments' => $slice,
        'totalCount'  => $totalCount,
        'page'        => $page,
        'pageSize'    => $pageSize,
    ]);
}

if ($method === 'GET' && preg_match('#^/api/tournaments/([^/]+)/players$#', $path, $m) === 1) {
    gameapiMockRequireAnyBearer();
    $tid = rawurldecode($m[1]);
    if (!isset($state['playersByTournament'][$tid])) {
        gameapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Tournament not found.']);
    }
    $players = array_map('gameapiMockPublicPlayer', (array) $state['playersByTournament'][$tid]);
    gameapiMockRespond(200, [
        'tournamentParentId' => is_numeric($tid) ? (int) $tid : $tid,
        'players'            => $players,
    ]);
}

if ($method === 'POST' && preg_match('#^/api/tournaments/([^/]+)/players/([^/]+)/adjustment$#', $path, $m) === 1) {
    gameapiMockRequireKey(gameapiMockAdjustmentKey());
    $tid       = rawurldecode($m[1]);
    $bgaUserId = rawurldecode($m[2]);

    if (!isset($state['playersByTournament'][$tid])) {
        gameapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Tournament not found.']);
    }

    $body = gameapiMockJsonBody();
    $note = trim((string) ($body['note'] ?? ''));
    if ($note === '') {
        gameapiMockRespond(400, ['title' => 'Bad Request', 'detail' => 'A non-empty note is required.']);
    }

    $winsAdj   = (int) ($body['winsAdjustment'] ?? 0);
    $lossesAdj = (int) ($body['lossesAdjustment'] ?? 0);

    $updated = null;
    foreach ($state['playersByTournament'][$tid] as &$player) {
        if ((string) ($player['bgaUserId'] ?? '') === $bgaUserId) {
            $player['adminWinsAdjustment']   = $winsAdj;
            $player['adminLossesAdjustment'] = $lossesAdj;
            $player['adminAdjustmentNote']   = $note;
            $updated = $player;
            break;
        }
    }
    unset($player);

    if ($updated === null) {
        gameapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Player not found in tournament.']);
    }

    // Append updated row to tournamentDecksLog if the player has decks so DeckApi sees the recomputed record.
    if (!empty($updated['decks'])) {
        $tournamentMeta = null;
        foreach ($state['tournaments'] ?? [] as $t) {
            if ((string) ($t['tournamentParentId'] ?? '') === $tid) {
                $tournamentMeta = $t;
                break;
            }
        }
        $decksForLog = array_values((array) $updated['decks']);
        $decksForLog[0]['wins']   = max(0, (int) ($decksForLog[0]['wins'] ?? $updated['wins']) + $winsAdj);
        $decksForLog[0]['losses'] = max(0, (int) ($decksForLog[0]['losses'] ?? $updated['losses']) + $lossesAdj);
        $state['tournamentDecksLog'][] = [
            'tournamentParentId' => (int) $tid,
            'tournamentName'     => $tournamentMeta['tournamentParentName'] ?? "Tournament {$tid}",
            'mode'               => $tournamentMeta['mode'] ?? 'FRONTIER',
            'bgaUserId'          => $updated['bgaUserId'],
            'reunionUserId'      => $updated['reunionUserId'] ?? null,
            'pseudo'             => $updated['pseudo'] ?? null,
            'decks'              => array_map(
                static fn(array $d): array => [
                    'deck'         => $d['deck'],
                    'games'        => (int) $d['games'],
                    'wins'         => (int) ($d['wins'] ?? 0),
                    'losses'       => (int) ($d['losses'] ?? 0),
                    'lastPlayedAt' => $d['lastPlayedAt'] ?? gmdate('Y-m-d\TH:i:s\Z'),
                ],
                $decksForLog
            ),
            'computedAt'         => gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    gameapiMockSaveState($state);
    gameapiMockRespond(200, gameapiMockPublicPlayer($updated));
}

if ($method === 'GET' && $path === '/api/tournament-decks') {
    gameapiMockRequireKey(gameapiMockDeckApiKey());
    $afterParam = $_GET['after'] ?? null;
    $after      = ($afterParam !== null && $afterParam !== '' && is_numeric($afterParam)) ? (int) $afterParam : -1;
    $pageSize   = max(1, min(500, (int) ($_GET['pageSize'] ?? 200)));

    $log   = (array) ($state['tournamentDecksLog'] ?? []);
    $total = count($log);
    $rows  = [];
    for ($i = max(0, $after + 1); $i < $total && count($rows) < $pageSize; $i++) {
        $rows[] = $log[$i];
    }

    $last    = min($after + $pageSize, $total - 1);
    $hasMore = $last < $total - 1;
    $next    = count($rows) > 0 ? (string) $last : ($after >= 0 ? (string) $after : null);

    gameapiMockRespond(200, [
        'players' => $rows,
        'next'    => $next,
        'hasMore' => $hasMore,
    ]);
}

gameapiMockRespond(404, ['title' => 'Not Found', 'detail' => "No mock route for {$method} {$path}."]);
