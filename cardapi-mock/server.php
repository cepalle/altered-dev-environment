<?php
declare(strict_types=1);

/**
 * Lightweight PHP mock of CardApi for local testing of all Admin > Referential screens
 * (Cards, Lore, Rulings, Releases, Search index, Ban lists, Formats) when the private
 * CardApi repository is not available locally. Public read endpoints proxy prod CardApi
 * (CARDAPI_MOCK_UPSTREAM, default https://cardapi.altered.re) with local write overlays.
 * Run with: php -S 0.0.0.0:8080 /app/server.php
 */

header('Content-Type: application/json; charset=utf-8');

const VALID_ENTRY_REGEX = '/^(?:[A-Z]{2}_\d+(?:_[A-Z0-9]+)?|ALT_[A-Z0-9]+_[A-Z0-9_]+)$/';

function cardapiMockUpstreamBase(): string
{
    $env = getenv('CARDAPI_MOCK_UPSTREAM');
    return is_string($env) && $env !== '' ? rtrim($env, '/') : 'https://cardapi.altered.re';
}

function cardapiMockFetchUpstream(string $pathAndQuery): array
{
    $url = cardapiMockUpstreamBase() . $pathAndQuery;
    $ch  = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    ]);
    $raw    = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err    = curl_error($ch);
    curl_close($ch);

    if (!is_string($raw) || $status === 0) {
        return ['status' => 502, 'data' => ['title' => 'Upstream unreachable', 'detail' => $err ?: 'Failed to reach upstream CardApi.'], 'raw' => ''];
    }
    $decoded = json_decode($raw, true);
    return ['status' => $status, 'data' => is_array($decoded) ? $decoded : null, 'raw' => $raw];
}

function cardapiMockRelayUpstream(string $pathAndQuery): never
{
    $res = cardapiMockFetchUpstream($pathAndQuery);
    if ($res['data'] !== null) {
        cardapiMockRespond($res['status'], $res['data']);
    }
    http_response_code($res['status']);
    echo $res['raw'] !== '' ? $res['raw'] : json_encode(['title' => 'Upstream error', 'detail' => 'HTTP ' . $res['status']]);
    exit;
}

function cardapiMockUuid(): string
{
    $b    = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function cardapiMockMergeLocaleMap(array $base, array $patch): array
{
    foreach ($patch as $locale => $val) {
        if ($val === '' || $val === null) {
            unset($base[$locale]);
        } else {
            $base[$locale] = (string) $val;
        }
    }
    return $base;
}

function cardapiMockRecordChange(array &$state, string $entityType, string $entityKey, string $operation, mixed $before, mixed $after, ?string $reason = null): void
{
    ['actor' => $actor, 'actorId' => $actorId] = cardapiMockActor();
    $state['changes'][] = [
        'entityType' => $entityType,
        'entityKey'  => $entityKey,
        'operation'  => $operation,
        'actor'      => $actor,
        'actorId'    => $actorId,
        'reason'     => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
        'createdAt'  => gmdate('c'),
        'releaseId'  => null,
        'before'     => $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'after'      => $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ];
}

function cardapiMockScopeChoices(int $familyId): array
{
    if ($familyId <= 0) {
        return [];
    }
    $res = cardapiMockFetchUpstream('/api/families/' . $familyId);
    if ($res['status'] !== 200 || !is_array($res['data'])) {
        return [];
    }
    $grouped = [];
    foreach ($res['data']['prints'] ?? [] as $p) {
        $ref   = (string) ($p['reference'] ?? '');
        $parts = explode('_', $ref);
        if (count($parts) < 6 || $parts[0] !== 'ALT' || str_starts_with($parts[5], 'U')) {
            continue;
        }
        $faction = $parts[3];
        $rarity  = $parts[5];
        $entry   = $faction . '_' . $parts[4] . '_' . $rarity;
        if (!isset($grouped[$entry])) {
            $grouped[$entry] = [
                'entry'   => $entry,
                'rarity'  => $rarity,
                'faction' => $faction,
                'prints'  => [],
            ];
        }
        $grouped[$entry]['prints'][] = $ref;
    }
    return array_values($grouped);
}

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
    $t1  = gmdate('c', time() - 86400 * 5);
    $t2  = gmdate('c', time() - 86400 * 3);
    $t3  = gmdate('c', time() - 86400 * 2);
    $t4  = gmdate('c', time() - 3600 * 6);
    $t5  = gmdate('c', time() - 1800);

    $ruling1 = [
        'id'           => '01a241c6-beba-7507-abec-2c8b2f7097d1',
        'cardFamilyId' => 280,
        'familyName'   => ['en_US' => 'Robin Hood', 'fr_FR' => 'Robin des Bois'],
        'scope'        => [],
        'date'         => '2024-11-15',
        'source'       => 'Equinox · OFFICIAL CARDS RULINGS',
        'title'        => ['en_US' => 'Reducing costs'],
        'question'     => ['en_US' => 'If I control Robin Hood, can my opponent reduce the cost of a card using an effect such as Martengale?'],
        'answer'       => ['en_US' => 'They can, but if this would bring the card cost under 2, the cost would remain 2.'],
    ];
    $ruling2 = [
        'id'           => '01a241c6-beba-7c54-923f-a233c365ff19',
        'cardFamilyId' => 280,
        'familyName'   => ['en_US' => 'Robin Hood', 'fr_FR' => 'Robin des Bois'],
        'scope'        => [],
        'date'         => '2024-11-15',
        'source'       => 'Equinox · OFFICIAL CARDS RULINGS',
        'title'        => ['en_US' => 'For free and cost change', 'fr_FR' => 'Gratuité et modification de coût'],
        'question'     => [
            'en_US' => 'What happens if a player plays a Character for free, such as with Auraq & Kibble\'s effect, while their opponent controls Robin Hood?',
            'fr_FR' => 'Que se passe-t-il si un joueur joue un Personnage gratuitement (par exemple avec l\'effet d\'Auraq & Kibble) alors que son adversaire contrôle Robin des Bois ?',
        ],
        'answer'       => [
            'en_US' => 'A free card remains free even against Robin Hood! Playing a card for free means bypassing its cost entirely, which is different from reducing it to zero.',
            'fr_FR' => 'Une carte jouée gratuitement reste gratuite même face à Robin des Bois ! Jouer une carte gratuitement contourne entièrement son coût, ce qui est différent de le réduire à zéro.',
        ],
    ];
    $ruling3 = [
        'id'           => '22222222-3333-4444-8555-000000000302',
        'cardFamilyId' => 302,
        'familyName'   => ['en_US' => 'Kelon Elemental', 'fr_FR' => 'Élémentaire de Kélon'],
        'scope'        => ['AX_04_R1'],
        'date'         => '2026-11-20',
        'source'       => 'Discord #rules-qa',
        'title'        => ['en_US' => 'Reserve boost trigger (Rare)', 'fr_FR' => 'Déclenchement du boost depuis la Réserve (Rare)'],
        'question'     => [
            'en_US' => 'Does {R} trigger if Kelon Elemental enters the Expedition zone directly from the Deck without passing through Reserve?',
            'fr_FR' => 'Est-ce que {R} se déclenche si l\'Élémentaire de Kélon arrive en Expédition directement depuis le Deck sans passer par la Réserve ?',
        ],
        'answer'       => [
            'en_US' => 'No. {R} only triggers when the card is played from Reserve.',
            'fr_FR' => 'Non. {R} ne se déclenche que lorsque la carte est jouée depuis la Réserve.',
        ],
    ];
    $ruling4 = [
        'id'           => '22222222-3333-4444-8555-000000000106',
        'cardFamilyId' => 106,
        'familyName'   => ['en_US' => 'Snoozer Shroom', 'fr_FR' => 'Champignon Exténueur', 'de_DE' => 'Schlummerpilz'],
        'scope'        => [],
        'date'         => '2026-10-08',
        'source'       => 'Equinox · Trial by Frost FAQ',
        'title'        => ['en_US' => 'Asleep at Dusk', 'fr_FR' => 'Endormi au Crépuscule', 'de_DE' => 'Schlafend in der Abenddämmerung'],
        'question'     => [
            'en_US' => 'Can a Character that gained [Asleep] after Dusk still contribute its statistics during progress?',
            'fr_FR' => 'Un Personnage qui gagne [Endormi] après le Crépuscule contribue-t-il encore à la progression ?',
            'de_DE' => 'Trägt ein Charakter, der nach der Abenddämmerung [Schlafend] erhält, noch zum Fortschritt bei?',
        ],
        'answer'       => [
            'en_US' => 'Yes, Dusk resolution already passed; [Asleep] will prevent it from advancing on the next Dusk.',
            'fr_FR' => 'Oui, la résolution du Crépuscule est déjà passée ; [Endormi] l\'empêchera d\'avancer au prochain Crépuscule.',
            'de_DE' => 'Ja, die Abenddämmerung ist bereits aufgelöst; [Schlafend] verhindert den Fortschritt erst bei der nächsten.',
        ],
    ];
    $ruling5 = [
        'id'           => '22222222-3333-4444-8555-000000000236',
        'cardFamilyId' => 236,
        'familyName'   => ['en_US' => 'Tiny Jinn', 'fr_FR' => 'Petit Djinn'],
        'scope'        => ['BR_06_R2'],
        'date'         => '2026-09-12',
        'source'       => '',
        'title'        => ['en_US' => 'Out-of-faction Rare mana ability', 'fr_FR' => 'Capacité de mana Rare hors faction'],
        'question'     => [
            'en_US' => 'When Tiny Jinn (Out-of-Faction Rare) leaves the Expedition to the Mana orb zone, does it enter exhausted?',
            'fr_FR' => 'Quand Petit Djinn (Rare hors faction) rejoint la zone de mana depuis l\'Expédition, arrive-t-il incliné ?',
        ],
        'answer'       => [
            'en_US' => 'Cards put into the Mana zone enter ready unless an effect specifies exhausted.',
            'fr_FR' => 'Les cartes placées en zone de mana arrivent redressées sauf mention contraire d\'un effet.',
        ],
    ];

    $lore1 = [
        'id'            => '018d61e2-8157-979c-79c0-c4d2ab90a4ac',
        'cardFamilyId'  => 280,
        'familyName'    => ['en_US' => 'Robin Hood', 'fr_FR' => 'Robin des Bois'],
        'name'          => 'Robin Hood',
        'type'          => 'CHARACTER',
        'cardReference' => '',
        'date'          => '364 AC',
        'narrator'      => 'Mack',
        'author'        => 'Yoshi',
        'flavorTextEn'  => 'Justice comes from a fair redistribution of wealth.',
        'flavorTextFr'  => 'La justice découle d\'une redistribution équitable des richesses.',
        'inspirationEn' => 'Robin Hood, a legendary hero from English folklore, is a kind-hearted outlaw from Sherwood Forest.',
        'inspirationFr' => 'Héros légendaire du folklore anglais, Robin des Bois est un brigand au bon cœur de la forêt de Sherwood.',
        'storyEn'       => "How amusing. A highway robber who now pretends to be a banker. I clean my claws while Waru and the Eidolon discuss in the alcove.",
        'storyFr'       => "Comme c'est amusant. Un bandit de grand chemin qui se fait désormais passer pour un banquier. Je me cure les griffes pendant que Waru et l'Eidolon discutent dans l'alcôve.",
    ];
    $lore2 = [
        'id'            => '149c35d2-b8f0-408d-97c5-00d7c73acf24',
        'cardFamilyId'  => 280,
        'familyName'    => ['en_US' => 'Robin Hood', 'fr_FR' => 'Robin des Bois'],
        'name'          => 'Robin Hood',
        'type'          => 'CHARACTER',
        'cardReference' => 'ALT_COREKS_B_OR_21',
        'date'          => '',
        'narrator'      => '',
        'author'        => '',
        'flavorTextEn'  => '"I think you have forgotten something. We keep a merry inn here in the greenwood, but whoever becomes our guest must pay his reckoning."',
        'flavorTextFr'  => '« L\'arc de l\'univers moral est long, mais il tend vers la justice. »',
        'inspirationEn' => '',
        'inspirationFr' => '',
        'storyEn'       => '',
        'storyFr'       => '',
    ];
    $lore3 = [
        'id'            => '33333333-4444-4555-8666-000000000302',
        'cardFamilyId'  => 302,
        'familyName'    => ['en_US' => 'Kelon Elemental', 'fr_FR' => 'Élémentaire de Kélon'],
        'name'          => 'Kelon Elemental',
        'type'          => 'CHARACTER',
        'cardReference' => '',
        'date'          => '392 AC',
        'narrator'      => 'Sierra',
        'author'        => 'Yoshi',
        'flavorTextEn'  => 'Pure crystallized energy given form and purpose.',
        'flavorTextFr'  => 'Une énergie pure cristallisée, dotée d\'une forme et d\'un dessein.',
        'inspirationEn' => 'Classic elemental spirits forged from industrial fuel crystals.',
        'inspirationFr' => 'Esprits élémentaires classiques forgés à partir de cristaux d\'énergie.',
        'storyEn'       => 'Even Oddball paused to admire the humming blue shard hovering above the Foundry.',
        'storyFr'       => 'Même Oddball s\'arrêta un instant pour admirer l\'éclat bleu bourdonnant au-dessus de la Fonderie.',
    ];
    $lore4 = [
        'id'                      => '33333333-4444-4555-8666-000000000999',
        'cardFamilyId'            => null,
        'familyName'              => null,
        'unresolvedCardReference' => 'ALT_CORE_B_AX_99_C',
        'name'                    => '',
        'type'                    => null,
        'cardReference'           => '',
        'date'                    => '393 AC',
        'narrator'                => 'Subhash',
        'author'                  => 'Yoshi',
        'flavorTextEn'            => 'An unlinked draft waiting for its card family.',
        'flavorTextFr'            => 'Un texte en attente d\'être rattaché à sa famille de cartes.',
        'inspirationEn'           => '',
        'inspirationFr'           => '',
        'storyEn'                 => 'Found in the archives without a matching family id — ideal to test linking.',
        'storyFr'                 => 'Retrouvé dans les archives sans famille associée — idéal pour tester le rattachement.',
    ];

    return [
        'seedVersion'   => 2,
        'banlistGroups' => [
            [
                'code'      => 'constructed',
                'label'     => 'NUC · Standard · Frontier',
                'formats'   => ['nuc', 'standard', 'frontier'],
                'banned'    => ['OR_21'],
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
                    [
                        'code'        => 'S6',
                        'label'       => 'Saison 6 (préparation)',
                        'allowlistId' => 'frontier_s06',
                        'banned'      => [],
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
            'upToDate'    => false,
            'version'     => 2,
            'publishedAt' => $t3,
            'publishedBy' => 'alice',
            'url'         => null,
        ],
        'allowlists' => [
            ['id' => 'frontier_s04', 'publishedVersion' => 1],
            ['id' => 'frontier_s05', 'publishedVersion' => 2],
            ['id' => 'frontier_s06', 'publishedVersion' => null],
        ],
        'releases' => [
            [
                'id'          => 1,
                'version'     => 1,
                'status'      => 'Published',
                'notes'       => 'Initial referential import (CORE + ALIZE).',
                'actor'       => 'seed',
                'createdAt'   => $t1,
                'publishedAt' => $t1,
                'changeCount' => 42,
                'commitSha'   => '1111111111111111111111111111111111111111',
                'attempts'    => 1,
            ],
            [
                'id'          => 2,
                'version'     => 2,
                'status'      => 'Published',
                'notes'       => 'Trial by Frost errata & French translations.',
                'actor'       => 'alice',
                'createdAt'   => $t2,
                'publishedAt' => $t2,
                'changeCount' => 8,
                'commitSha'   => '2222222222222222222222222222222222222222',
                'attempts'    => 1,
            ],
            [
                'id'          => 3,
                'version'     => 3,
                'status'      => 'Published',
                'notes'       => 'Season 5 Frontier allowlist & EOLE previews.',
                'actor'       => 'alice',
                'createdAt'   => $t3,
                'publishedAt' => $t3,
                'changeCount' => 5,
                'commitSha'   => '3333333333333333333333333333333333333333',
                'attempts'    => 1,
            ],
            [
                'id'          => 4,
                'version'     => 4,
                'status'      => 'Published',
                'notes'       => 'Imported official Equinox rulings.',
                'actor'       => 'seed',
                'createdAt'   => $t4,
                'publishedAt' => $t4,
                'changeCount' => 2,
                'commitSha'   => '4444444444444444444444444444444444444444',
                'attempts'    => 1,
            ],
        ],
        'changes' => [
            [
                'entityType' => 'ruling',
                'entityKey'  => $ruling1['id'],
                'operation'  => 'create',
                'actor'      => 'seed',
                'actorId'    => null,
                'reason'     => 'Imported from Equinox official rulings',
                'createdAt'  => $t4,
                'releaseId'  => 4,
                'before'     => null,
                'after'      => json_encode($ruling1, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
            [
                'entityType' => 'loreStory',
                'entityKey'  => $lore1['id'],
                'operation'  => 'update',
                'actor'      => 'seed',
                'actorId'    => null,
                'reason'     => 'Synced official lore text',
                'createdAt'  => $t4,
                'releaseId'  => 4,
                'before'     => json_encode(['narrator' => ''], JSON_UNESCAPED_SLASHES),
                'after'      => json_encode(['narrator' => 'Mack'], JSON_UNESCAPED_SLASHES),
            ],
            [
                'entityType' => 'banlist',
                'entityKey'  => 'group:constructed',
                'operation'  => 'update',
                'actor'      => 'seed',
                'actorId'    => null,
                'reason'     => 'Initial dev mock banlist',
                'createdAt'  => $t5,
                'releaseId'  => null,
                'before'     => json_encode(['banned' => [], 'suspended' => []], JSON_UNESCAPED_SLASHES),
                'after'      => json_encode(['banned' => ['OR_21'], 'suspended' => ['OR_27_R1']], JSON_UNESCAPED_SLASHES),
            ],
            [
                'entityType' => 'cardFamily',
                'entityKey'  => '302',
                'operation'  => 'update',
                'actor'      => 'alice',
                'actorId'    => '11111111-1111-1111-1111-111111111111',
                'reason'     => 'Sample pending family edit',
                'createdAt'  => $t5,
                'releaseId'  => null,
                'before'     => json_encode(['flavorText' => ['fr_FR' => 'Ancien texte d\'ambiance']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'after'      => json_encode(['flavorText' => ['fr_FR' => 'Nouveau texte d\'ambiance (test)']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
            [
                'entityType' => 'print',
                'entityKey'  => 'ALT_CORE_B_AX_04_C',
                'operation'  => 'update',
                'actor'      => 'alice',
                'actorId'    => '11111111-1111-1111-1111-111111111111',
                'reason'     => 'Mark sample print erratum flag',
                'createdAt'  => $t5,
                'releaseId'  => null,
                'before'     => json_encode(['isErrated' => false], JSON_UNESCAPED_SLASHES),
                'after'      => json_encode(['isErrated' => true], JSON_UNESCAPED_SLASHES),
            ],
            [
                'entityType' => 'ruling',
                'entityKey'  => $ruling3['id'],
                'operation'  => 'create',
                'actor'      => 'seed',
                'actorId'    => null,
                'reason'     => 'Added Kelon Elemental Reserve Q&A',
                'createdAt'  => $now,
                'releaseId'  => null,
                'before'     => null,
                'after'      => json_encode($ruling3, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
            [
                'entityType' => 'loreStory',
                'entityKey'  => $lore3['id'],
                'operation'  => 'create',
                'actor'      => 'seed',
                'actorId'    => null,
                'reason'     => 'Added Kelon Elemental lore sample',
                'createdAt'  => $now,
                'releaseId'  => null,
                'before'     => null,
                'after'      => json_encode($lore3, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
        ],
        'familyOverrides' => [],
        'printOverrides'  => [],
        'rulings'         => [$ruling1, $ruling2, $ruling3, $ruling4, $ruling5],
        'deletedRulings'  => [],
        'upstreamRulings' => [],
        'lore'            => [$lore1, $lore2, $lore3, $lore4],
        'deletedLore'     => [],
        'upstreamLore'    => [],
        'indexBuilds'     => [
            [
                'id'             => 1,
                'releaseVersion' => 3,
                'status'         => 'Published',
                'actor'          => 'alice',
                'createdAt'      => $t3,
                'startedAt'      => $t3,
                'finishedAt'     => gmdate('c', time() - 86400 * 2 + 78),
                'archiveBytes'   => 78960000,
                'indexVersion'   => '2',
                'uniqueSets'     => ['CORE', 'ALIZE', 'BISE', 'CYCLONE', 'DUSTER', 'EOLE'],
                'sha256'         => '4b8f9c2d1a0e7f6b5c4d3e2f1a0b9c8d7e6f5a4b3c2d1e0f9a8b7c6d5e4fe21a',
                'log'            => "Indexing release v3...\nIndexed 527 families and 5,455,928 unique cards.\nPacked full_index.tar.zst (75.3 MB).\nUploaded to public bucket.\nDone.\n",
            ],
            [
                'id'             => 2,
                'releaseVersion' => 4,
                'status'         => 'Failed',
                'actor'          => 'seed',
                'createdAt'      => $t4,
                'startedAt'      => $t4,
                'finishedAt'     => gmdate('c', time() - 3600 * 6 + 19),
                'archiveBytes'   => null,
                'indexVersion'   => '2',
                'uniqueSets'     => ['CORE', 'ALIZE', 'BISE', 'CYCLONE', 'DUSTER', 'EOLE'],
                'sha256'         => null,
                'error'          => 'Mock failure on EOLE shard verification (click Construire l\'index to run a clean v4 build).',
                'log'            => "Indexing release v4...\nBuilding shard EOLE...\nERROR: Mock shard checksum mismatch.\n",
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
    if (!is_array($data) || (int) ($data['seedVersion'] ?? 1) < 2) {
        $state = cardapiMockDefaultState();
        cardapiMockSaveState($state);
        return $state;
    }
    foreach (['familyOverrides', 'printOverrides', 'rulings', 'deletedRulings', 'upstreamRulings', 'lore', 'deletedLore', 'upstreamLore', 'releases', 'indexBuilds'] as $k) {
        if (!isset($data[$k]) || !is_array($data[$k])) {
            $data[$k] = [];
        }
    }
    return $data;
}

function cardapiMockKnownFamilies(): array
{
    return [
        'OR_21' => ['familyId' => 280, 'name' => ['en_US' => 'Robin Hood', 'fr_FR' => 'Robin des Bois']],
        'OR_27' => ['familyId' => 261, 'name' => ['en_US' => 'Celebration Day', 'fr_FR' => 'Jour de Célébration']],
        'AX_04' => ['familyId' => 302, 'name' => ['en_US' => 'Kelon Elemental', 'fr_FR' => 'Élémentaire de Kélon']],
        'BR_06' => ['familyId' => 236, 'name' => ['en_US' => 'Tiny Jinn', 'fr_FR' => 'Petit Djinn']],
        'MU_32' => ['familyId' => 106, 'name' => ['en_US' => 'Snoozer Shroom', 'fr_FR' => 'Champignon Exténueur']],
        'LY_01' => ['familyId' => 121, 'name' => ['en_US' => 'Nevenka & Blotch', 'fr_FR' => 'Nevenka & Blotch']],
        'MU_01' => ['familyId' => 200, 'name' => ['en_US' => 'Teija & Nauraa', 'fr_FR' => 'Teija & Nauraa']],
        'YZ_01' => ['familyId' => 87,  'name' => ['en_US' => 'Akesha & Taru', 'fr_FR' => 'Akesha & Taru']],
        'OR_01' => ['familyId' => 52,  'name' => ['en_US' => 'Sigismar & Wingspan', 'fr_FR' => 'Sigismar & Wingspan']],
        'AX_01' => ['familyId' => 69,  'name' => ['en_US' => 'Sierra & Oddball', 'fr_FR' => 'Sierra & Oddball']],
        'BR_01' => ['familyId' => 43,  'name' => ['en_US' => 'Kojo & Booda', 'fr_FR' => 'Kojo & Booda']],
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
    if (str_starts_with($entry, 'ALT_') && preg_match(VALID_ENTRY_REGEX, $entry) === 1) {
        $up = cardapiMockFetchUpstream('/api/cards/' . rawurlencode($entry));
        if ($up['status'] === 200 && !empty($up['data']['family']['id'])) {
            return [
                'entry'    => $entry,
                'familyId' => (int) $up['data']['family']['id'],
                'name'     => $up['data']['family']['name'] ?? null,
            ];
        }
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
$uri    = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path   = (string) parse_url($uri, PHP_URL_PATH);
$query  = (string) parse_url($uri, PHP_URL_QUERY);
$qs     = $query !== '' ? '?' . $query : '';

if (str_starts_with($path, '/api/admin/')) {
    cardapiMockRequireAdminKey();
}

$state = cardapiMockLoadState();

if ($method === 'GET' && ($path === '/healthz' || $path === '/health')) {
    cardapiMockRespond(200, ['ok' => true]);
}

if ($method === 'POST' && $path === '/api/admin/mock/reset') {
    $state = cardapiMockDefaultState();
    cardapiMockSaveState($state);
    cardapiMockRespond(200, ['reset' => true, 'seedVersion' => $state['seedVersion']]);
}

// ── Public CardApi read proxy (with local mock overlays) ─────────────────────────────────────────────────────
if ($method === 'GET' && ($path === '/api/referentials' || $path === '/api/artists' || $path === '/api/families' || $path === '/api/card_groups')) {
    cardapiMockRelayUpstream($path . $qs);
}

if ($method === 'GET' && preg_match('#^/api/families/(\d+)/uniques$#', $path, $m) === 1) {
    cardapiMockRelayUpstream($path . $qs);
}

if ($method === 'GET' && preg_match('#^/api/families/(\d+)/history$#', $path, $m) === 1) {
    $familyId = $m[1];
    $res      = cardapiMockFetchUpstream('/api/families/' . $familyId . '/history');
    if ($res['status'] !== 200 || !is_array($res['data'])) {
        cardapiMockRespond($res['status'], $res['data'] ?? ['title' => 'Upstream error']);
    }
    $local = array_values(array_filter(
        $state['changes'] ?? [],
        static fn(array $c): bool => ($c['entityType'] ?? '') === 'cardFamily' && (string) ($c['entityKey'] ?? '') === $familyId
    ));
    cardapiMockRespond(200, array_merge(array_reverse($local), $res['data']));
}

if ($method === 'GET' && preg_match('#^/api/families/(\d+)$#', $path, $m) === 1) {
    $familyId = (int) $m[1];
    $key      = (string) $familyId;
    $res      = cardapiMockFetchUpstream('/api/families/' . $familyId);
    if ($res['status'] !== 200 || !is_array($res['data'])) {
        cardapiMockRespond($res['status'], $res['data'] ?? ['title' => 'Not Found']);
    }
    $data = $res['data'];

    $ov = $state['familyOverrides'][$key] ?? null;
    if (is_array($ov) && is_array($data['family'] ?? null)) {
        foreach (['name', 'flavorText'] as $locField) {
            if (isset($ov[$locField]) && is_array($ov[$locField])) {
                $data['family'][$locField] = cardapiMockMergeLocaleMap((array) ($data['family'][$locField] ?? []), $ov[$locField]);
            }
        }
        foreach (['cardTypeReference', 'subTypes'] as $plain) {
            if (array_key_exists($plain, $ov)) {
                $data['family'][$plain] = $ov[$plain];
            }
        }
    }

    $deletedRulings = array_flip($state['deletedRulings']);
    $cacheDirty     = false;
    $familyName     = $data['family']['name'] ?? [];
    $familyType     = $data['family']['cardTypeReference'] ?? null;
    $rulingsById    = [];
    foreach ($data['rulings'] ?? [] as $r) {
        if (!empty($r['id']) && !isset($deletedRulings[$r['id']])) {
            $rid = strtolower((string) $r['id']);
            if (!isset($state['upstreamRulings'][$rid])) {
                $state['upstreamRulings'][$rid] = $r + ['cardFamilyId' => $familyId, 'familyName' => $familyName];
                $cacheDirty = true;
            }
            $rulingsById[$rid] = $r;
        }
    }
    foreach ($state['rulings'] as $r) {
        if ((int) ($r['cardFamilyId'] ?? 0) === $familyId && !empty($r['id'])) {
            $rulingsById[strtolower((string) $r['id'])] = $r;
        }
    }
    $data['rulings'] = array_values($rulingsById);

    $deletedLore = array_flip($state['deletedLore']);
    $loreById    = [];
    foreach ($data['lore'] ?? [] as $l) {
        if (!empty($l['id']) && !isset($deletedLore[$l['id']])) {
            $lid = strtolower((string) $l['id']);
            if (!isset($state['upstreamLore'][$lid])) {
                $state['upstreamLore'][$lid] = $l + [
                    'familyName' => $familyName,
                    'name'       => $familyName['en_US'] ?? '',
                    'type'       => $familyType,
                ];
                $cacheDirty = true;
            }
            $loreById[$lid] = $l;
        }
    }
    foreach ($state['lore'] as $l) {
        if ((int) ($l['cardFamilyId'] ?? 0) === $familyId && !empty($l['id'])) {
            $loreById[strtolower((string) $l['id'])] = $l;
        }
    }
    $data['lore'] = array_values($loreById);

    if ($cacheDirty) {
        cardapiMockSaveState($state);
    }

    cardapiMockRespond(200, $data);
}

if ($method === 'GET' && preg_match('#^/api/cards/reference/([^/]+)$#', $path) === 1) {
    cardapiMockRelayUpstream($path . $qs);
}

if ($method === 'GET' && preg_match('#^/api/cards/([^/]+)$#', $path, $m) === 1) {
    $ref = rawurldecode($m[1]);
    $res = cardapiMockFetchUpstream('/api/cards/' . rawurlencode($ref));
    if ($res['status'] !== 200 || !is_array($res['data'])) {
        cardapiMockRespond($res['status'], $res['data'] ?? ['title' => 'Not Found']);
    }
    $data = $res['data'];
    $ov   = $state['printOverrides'][$ref] ?? null;
    if (is_array($ov) && is_array($data['print'] ?? null)) {
        foreach (['artistId', 'collectorNumberFormatted'] as $f) {
            if (array_key_exists($f, $ov)) {
                $data['print'][$f] = $ov[$f];
            }
        }
        foreach ((array) ($ov['flags'] ?? []) as $flag => $on) {
            $data['print'][$flag] = (bool) $on;
        }
        foreach ((array) ($ov['stats'] ?? []) as $stat => $val) {
            $data['print'][$stat] = $val;
        }
    }
    cardapiMockRespond(200, $data);
}

// ── Admin: card family & print mock edits ────────────────────────────────────────────────────────────────────
if ($method === 'PATCH' && preg_match('#^/api/admin/families/(\d+)$#', $path, $m) === 1) {
    $key  = $m[1];
    $body = cardapiMockJsonBody();
    $prev = $state['familyOverrides'][$key] ?? [];
    $next = $prev;
    foreach (['name', 'flavorText'] as $locField) {
        if (isset($body[$locField]) && is_array($body[$locField])) {
            $next[$locField] = array_merge((array) ($next[$locField] ?? []), $body[$locField]);
        }
    }
    foreach (['cardTypeReference', 'subTypes'] as $plain) {
        if (array_key_exists($plain, $body)) {
            $next[$plain] = $body[$plain];
        }
    }
    $state['familyOverrides'][$key] = $next;
    cardapiMockRecordChange($state, 'cardFamily', $key, 'update', $prev ?: null, $next, $body['reason'] ?? null);
    cardapiMockSaveState($state);
    cardapiMockRespond(200, ['ok' => true]);
}

if ($method === 'PATCH' && preg_match('#^/api/admin/prints/([^/]+)$#', $path, $m) === 1) {
    $ref  = rawurldecode($m[1]);
    $body = cardapiMockJsonBody();
    $prev = $state['printOverrides'][$ref] ?? [];
    $next = $prev;
    foreach (['artistId', 'collectorNumberFormatted'] as $f) {
        if (array_key_exists($f, $body)) {
            $next[$f] = $body[$f];
        }
    }
    if (isset($body['flags']) && is_array($body['flags'])) {
        $next['flags'] = array_merge((array) ($next['flags'] ?? []), $body['flags']);
    }
    if (isset($body['stats']) && is_array($body['stats'])) {
        $next['stats'] = array_merge((array) ($next['stats'] ?? []), $body['stats']);
    }
    $state['printOverrides'][$ref] = $next;
    cardapiMockRecordChange($state, 'print', $ref, 'update', $prev ?: null, $next, $body['reason'] ?? null);
    cardapiMockSaveState($state);
    cardapiMockRespond(200, ['ok' => true]);
}

// ── Admin: Rulings (mock CRUD) ───────────────────────────────────────────────────────────────────────────────
if ($method === 'GET' && $path === '/api/admin/rulings/scope-choices') {
    $familyId = (int) ($_GET['familyId'] ?? 0);
    cardapiMockRespond(200, cardapiMockScopeChoices($familyId));
}

if ($method === 'GET' && $path === '/api/admin/rulings') {
    $q        = trim((string) ($_GET['q'] ?? ''));
    $familyId = isset($_GET['familyId']) && $_GET['familyId'] !== '' ? (int) $_GET['familyId'] : null;
    $page     = max(1, (int) ($_GET['page'] ?? 1));
    $pageSize = 30;
    $items    = array_values(array_filter(array_reverse($state['rulings']), static function (array $r) use ($q, $familyId): bool {
        if ($familyId !== null && (int) ($r['cardFamilyId'] ?? 0) !== $familyId) {
            return false;
        }
        if ($q === '') {
            return true;
        }
        $haystack = json_encode([$r['familyName'] ?? [], $r['title'] ?? [], $r['question'] ?? [], $r['answer'] ?? []], JSON_UNESCAPED_UNICODE);
        return is_string($haystack) && stripos($haystack, $q) !== false;
    }));
    $total = count($items);
    $slice = array_slice($items, ($page - 1) * $pageSize, $pageSize);
    cardapiMockRespond(200, ['items' => $slice, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize]);
}

if ($method === 'GET' && preg_match('#^/api/admin/rulings/([0-9a-f-]+)$#i', $path, $m) === 1) {
    $id = strtolower($m[1]);
    foreach ($state['rulings'] as $r) {
        if (strtolower((string) ($r['id'] ?? '')) === $id) {
            cardapiMockRespond(200, [
                'ruling'       => $r,
                'scopeChoices' => cardapiMockScopeChoices((int) ($r['cardFamilyId'] ?? 0)),
            ]);
        }
    }
    if (isset($state['upstreamRulings'][$id]) && !in_array($id, $state['deletedRulings'], true)) {
        $r = $state['upstreamRulings'][$id];
        cardapiMockRespond(200, [
            'ruling'       => $r,
            'scopeChoices' => cardapiMockScopeChoices((int) ($r['cardFamilyId'] ?? 0)),
        ]);
    }
    cardapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Ruling not found in cardapi-mock.']);
}

if ($method === 'POST' && $path === '/api/admin/rulings') {
    $body     = cardapiMockJsonBody();
    $familyId = (int) ($body['cardFamilyId'] ?? 0);
    $qEn      = trim((string) ($body['question']['en_US'] ?? ''));
    $aEn      = trim((string) ($body['answer']['en_US'] ?? ''));
    if ($familyId <= 0 || $qEn === '' || $aEn === '') {
        cardapiMockRespond(422, ['title' => 'Validation error', 'detail' => 'cardFamilyId, question.en_US and answer.en_US are required.']);
    }
    $famRes     = cardapiMockFetchUpstream('/api/families/' . $familyId);
    $familyName = $famRes['status'] === 200 ? ($famRes['data']['family']['name'] ?? []) : [];
    $id         = cardapiMockUuid();
    $ruling     = [
        'id'           => $id,
        'cardFamilyId' => $familyId,
        'familyName'   => $familyName,
        'scope'        => array_values((array) ($body['scope'] ?? [])),
        'date'         => (string) ($body['date'] ?? ''),
        'source'       => (string) ($body['source'] ?? ''),
        'title'        => cardapiMockMergeLocaleMap([], (array) ($body['title'] ?? [])),
        'question'     => cardapiMockMergeLocaleMap([], (array) ($body['question'] ?? [])),
        'answer'       => cardapiMockMergeLocaleMap([], (array) ($body['answer'] ?? [])),
    ];
    $state['rulings'][] = $ruling;
    cardapiMockRecordChange($state, 'ruling', $id, 'create', null, $ruling, $body['reason'] ?? null);
    cardapiMockSaveState($state);
    cardapiMockRespond(201, ['id' => $id]);
}

if ($method === 'PUT' && preg_match('#^/api/admin/rulings/([0-9a-f-]+)$#i', $path, $m) === 1) {
    $id   = strtolower($m[1]);
    $body = cardapiMockJsonBody();
    $foundIdx = null;
    $existing = null;
    foreach ($state['rulings'] as $idx => $item) {
        if (strtolower((string) ($item['id'] ?? '')) === $id) {
            $foundIdx = $idx;
            $existing = $item;
            break;
        }
    }
    if ($existing === null && isset($state['upstreamRulings'][$id]) && !in_array($id, $state['deletedRulings'], true)) {
        $existing = $state['upstreamRulings'][$id];
    }
    if ($existing !== null) {
        $next = $existing;
        if (!empty($body['cardFamilyId']) && (int) $body['cardFamilyId'] !== (int) ($existing['cardFamilyId'] ?? 0)) {
            $next['cardFamilyId'] = (int) $body['cardFamilyId'];
            $famRes               = cardapiMockFetchUpstream('/api/families/' . $next['cardFamilyId']);
            $next['familyName']   = $famRes['status'] === 200 ? ($famRes['data']['family']['name'] ?? []) : [];
        }
        foreach (['scope', 'date', 'source'] as $f) {
            if (array_key_exists($f, $body)) {
                $next[$f] = $f === 'scope' ? array_values((array) $body[$f]) : (string) $body[$f];
            }
        }
        foreach (['title', 'question', 'answer'] as $locField) {
            if (isset($body[$locField]) && is_array($body[$locField])) {
                $next[$locField] = cardapiMockMergeLocaleMap((array) ($next[$locField] ?? []), $body[$locField]);
            }
        }
        if ($foundIdx !== null) {
            $state['rulings'][$foundIdx] = $next;
        } else {
            $state['rulings'][] = $next;
        }
        cardapiMockRecordChange($state, 'ruling', $id, 'update', $existing, $next, $body['reason'] ?? null);
        cardapiMockSaveState($state);
        cardapiMockRespond(200, ['id' => $id]);
    }
    cardapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Ruling not found in cardapi-mock.']);
}

if ($method === 'DELETE' && preg_match('#^/api/admin/rulings/([0-9a-f-]+)$#i', $path, $m) === 1) {
    $id     = strtolower($m[1]);
    $reason = isset($_GET['reason']) ? (string) $_GET['reason'] : null;
    $deleted = null;
    foreach ($state['rulings'] as $idx => $existing) {
        if (strtolower((string) ($existing['id'] ?? '')) === $id) {
            $deleted = $existing;
            array_splice($state['rulings'], $idx, 1);
            break;
        }
    }
    if ($deleted === null && isset($state['upstreamRulings'][$id]) && !in_array($id, $state['deletedRulings'], true)) {
        $deleted = $state['upstreamRulings'][$id];
    }
    if ($deleted !== null) {
        if (!in_array($id, $state['deletedRulings'], true)) {
            $state['deletedRulings'][] = $id;
        }
        cardapiMockRecordChange($state, 'ruling', $id, 'delete', $deleted, null, $reason);
        cardapiMockSaveState($state);
        cardapiMockRespond(200, ['deleted' => true]);
    }
    cardapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Ruling not found in cardapi-mock.']);
}

// ── Admin: Lore (mock CRUD) ──────────────────────────────────────────────────────────────────────────────────
if ($method === 'GET' && $path === '/api/admin/lore') {
    $q          = trim((string) ($_GET['q'] ?? ''));
    $unresolved = ($_GET['unresolved'] ?? '') === 'true';
    $page       = max(1, (int) ($_GET['page'] ?? 1));
    $pageSize   = 30;
    $items      = array_values(array_filter(array_reverse($state['lore']), static function (array $l) use ($q, $unresolved): bool {
        if ($unresolved && !empty($l['cardFamilyId'])) {
            return false;
        }
        if ($q === '') {
            return true;
        }
        $haystack = json_encode([$l['name'] ?? '', $l['familyName'] ?? [], $l['narrator'] ?? '', $l['storyEn'] ?? '', $l['storyFr'] ?? ''], JSON_UNESCAPED_UNICODE);
        return is_string($haystack) && stripos($haystack, $q) !== false;
    }));
    $total = count($items);
    $slice = array_slice($items, ($page - 1) * $pageSize, $pageSize);
    cardapiMockRespond(200, ['items' => $slice, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize]);
}

if ($method === 'GET' && preg_match('#^/api/admin/lore/([0-9a-f-]+)$#i', $path, $m) === 1) {
    $id = strtolower($m[1]);
    foreach ($state['lore'] as $l) {
        if (strtolower((string) ($l['id'] ?? '')) === $id) {
            cardapiMockRespond(200, $l);
        }
    }
    if (isset($state['upstreamLore'][$id]) && !in_array($id, $state['deletedLore'], true)) {
        cardapiMockRespond(200, $state['upstreamLore'][$id]);
    }
    cardapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Lore story not found in cardapi-mock.']);
}

if ($method === 'POST' && $path === '/api/admin/lore') {
    $body       = cardapiMockJsonBody();
    $familyId   = !empty($body['cardFamilyId']) ? (int) $body['cardFamilyId'] : null;
    $famRes     = $familyId ? cardapiMockFetchUpstream('/api/families/' . $familyId) : null;
    $family     = ($famRes && $famRes['status'] === 200) ? ($famRes['data']['family'] ?? []) : [];
    $id         = cardapiMockUuid();
    $story      = [
        'id'           => $id,
        'cardFamilyId' => $familyId,
        'familyName'   => $family['name'] ?? [],
        'name'         => $family['name']['en_US'] ?? '',
        'type'         => $family['cardTypeReference'] ?? null,
    ];
    foreach (['cardReference', 'date', 'narrator', 'author', 'flavorTextEn', 'flavorTextFr', 'inspirationEn', 'inspirationFr', 'storyEn', 'storyFr'] as $f) {
        $story[$f] = (string) ($body[$f] ?? '');
    }
    $state['lore'][] = $story;
    cardapiMockRecordChange($state, 'loreStory', $id, 'create', null, $story, $body['reason'] ?? null);
    cardapiMockSaveState($state);
    cardapiMockRespond(201, ['id' => $id]);
}

if ($method === 'PUT' && preg_match('#^/api/admin/lore/([0-9a-f-]+)$#i', $path, $m) === 1) {
    $id       = strtolower($m[1]);
    $body     = cardapiMockJsonBody();
    $foundIdx = null;
    $existing = null;
    foreach ($state['lore'] as $idx => $item) {
        if (strtolower((string) ($item['id'] ?? '')) === $id) {
            $foundIdx = $idx;
            $existing = $item;
            break;
        }
    }
    if ($existing === null && isset($state['upstreamLore'][$id]) && !in_array($id, $state['deletedLore'], true)) {
        $existing = $state['upstreamLore'][$id];
    }
    if ($existing !== null) {
        $next = $existing;
        if (!empty($body['cardFamilyId']) && (int) $body['cardFamilyId'] !== (int) ($existing['cardFamilyId'] ?? 0)) {
            $next['cardFamilyId'] = (int) $body['cardFamilyId'];
            $famRes               = cardapiMockFetchUpstream('/api/families/' . $next['cardFamilyId']);
            $family               = $famRes['status'] === 200 ? ($famRes['data']['family'] ?? []) : [];
            $next['familyName']   = $family['name'] ?? [];
            $next['name']         = $family['name']['en_US'] ?? '';
            $next['type']         = $family['cardTypeReference'] ?? null;
        }
        foreach (['cardReference', 'date', 'narrator', 'author', 'flavorTextEn', 'flavorTextFr', 'inspirationEn', 'inspirationFr', 'storyEn', 'storyFr'] as $f) {
            if (array_key_exists($f, $body)) {
                $next[$f] = (string) $body[$f];
            }
        }
        if ($foundIdx !== null) {
            $state['lore'][$foundIdx] = $next;
        } else {
            $state['lore'][] = $next;
        }
        cardapiMockRecordChange($state, 'loreStory', $id, 'update', $existing, $next, $body['reason'] ?? null);
        cardapiMockSaveState($state);
        cardapiMockRespond(200, ['id' => $id]);
    }
    cardapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Lore story not found in cardapi-mock.']);
}

if ($method === 'DELETE' && preg_match('#^/api/admin/lore/([0-9a-f-]+)$#i', $path, $m) === 1) {
    $id      = strtolower($m[1]);
    $reason  = isset($_GET['reason']) ? (string) $_GET['reason'] : null;
    $deleted = null;
    foreach ($state['lore'] as $idx => $existing) {
        if (strtolower((string) ($existing['id'] ?? '')) !== $id) {
            continue;
        }
        $deleted = $existing;
        array_splice($state['lore'], $idx, 1);
        break;
    }
    if ($deleted === null && isset($state['upstreamLore'][$id]) && !in_array($id, $state['deletedLore'], true)) {
        $deleted = $state['upstreamLore'][$id];
    }
    if ($deleted !== null) {
        if (!in_array($id, $state['deletedLore'], true)) {
            $state['deletedLore'][] = $id;
        }
        cardapiMockRecordChange($state, 'loreStory', $id, 'delete', $deleted, null, $reason);
        cardapiMockSaveState($state);
        cardapiMockRespond(200, ['deleted' => true]);
    }
    cardapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Lore story not found in cardapi-mock.']);
}

// ── Admin: Releases & Search Index (mock) ────────────────────────────────────────────────────────────────────
if ($method === 'GET' && $path === '/api/admin/releases') {
    $pending = count(array_filter($state['changes'] ?? [], static fn(array $c): bool => ($c['releaseId'] ?? null) === null));
    cardapiMockRespond(200, [
        'releases'       => array_reverse($state['releases']),
        'pendingChanges' => $pending,
    ]);
}

if ($method === 'POST' && $path === '/api/admin/releases') {
    $body    = cardapiMockJsonBody();
    ['actor' => $actor] = cardapiMockActor();
    $maxVer  = 0;
    foreach ($state['releases'] as $rel) {
        $maxVer = max($maxVer, (int) ($rel['version'] ?? 0));
    }
    $version = $maxVer + 1;
    $id      = count($state['releases']) + 1;
    $now     = gmdate('c');
    $count   = 0;
    foreach ($state['changes'] as $idx => $c) {
        if (($c['releaseId'] ?? null) === null) {
            $state['changes'][$idx]['releaseId'] = $id;
            $count++;
        }
    }
    $state['releases'][] = [
        'id'          => $id,
        'version'     => $version,
        'status'      => 'Published',
        'notes'       => isset($body['notes']) ? (string) $body['notes'] : '',
        'actor'       => $actor,
        'createdAt'   => $now,
        'publishedAt' => $now,
        'changeCount' => $count,
        'commitSha'   => null,
        'attempts'    => 1,
    ];
    cardapiMockSaveState($state);
    cardapiMockRespond(201, ['id' => $id, 'version' => $version, 'status' => 'Published']);
}

if ($method === 'GET' && $path === '/api/admin/search-index') {
    cardapiMockRespond(200, [
        'builds'     => array_reverse($state['indexBuilds']),
        'archiveUrl' => null,
    ]);
}

if ($method === 'GET' && preg_match('#^/api/admin/search-index/(\d+)$#', $path, $m) === 1) {
    $buildId = (int) $m[1];
    foreach ($state['indexBuilds'] as $b) {
        if ((int) ($b['id'] ?? 0) === $buildId) {
            cardapiMockRespond(200, $b);
        }
    }
    cardapiMockRespond(404, ['title' => 'Not Found', 'detail' => 'Build not found in cardapi-mock.']);
}

if ($method === 'POST' && $path === '/api/admin/search-index') {
    $body   = cardapiMockJsonBody();
    ['actor' => $actor] = cardapiMockActor();
    $ver    = (int) ($body['releaseVersion'] ?? 0);
    if ($ver <= 0) {
        foreach ($state['releases'] as $rel) {
            $ver = max($ver, (int) ($rel['version'] ?? 0));
        }
    }
    $id    = count($state['indexBuilds']) + 1;
    $now   = gmdate('c');
    $build = [
        'id'             => $id,
        'releaseVersion' => $ver,
        'status'         => 'Published',
        'actor'          => $actor,
        'createdAt'      => $now,
        'startedAt'      => $now,
        'finishedAt'     => $now,
        'archiveBytes'   => 0,
        'indexVersion'   => 'mock',
        'uniqueSets'     => [],
        'sha256'         => null,
        'log'            => "Mock search index build #{$id} for release v{$ver}.\n",
    ];
    $state['indexBuilds'][] = $build;
    cardapiMockSaveState($state);
    cardapiMockRespond(201, $build);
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
    $pending    = ($_GET['pending'] ?? '') === 'true';
    $actorId    = isset($_GET['actorId']) ? trim((string) $_GET['actorId']) : '';
    $page       = max(1, (int) ($_GET['page'] ?? 1));
    $pageSize   = 50;
    $items      = array_values(array_filter(
        $state['changes'] ?? [],
        static function (array $c) use ($entityType, $entityKey, $pending, $actorId): bool {
            if ($entityType !== '' && (string) ($c['entityType'] ?? '') !== $entityType) {
                return false;
            }
            if ($entityKey !== '' && (string) ($c['entityKey'] ?? '') !== $entityKey) {
                return false;
            }
            if ($pending && ($c['releaseId'] ?? null) !== null) {
                return false;
            }
            if ($actorId !== '' && (string) ($c['actorId'] ?? '') !== $actorId) {
                return false;
            }
            return true;
        }
    ));
    $items = array_reverse($items);
    $total = count($items);
    $slice = array_slice($items, ($page - 1) * $pageSize, $pageSize);
    cardapiMockRespond(200, ['items' => $slice, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize]);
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
