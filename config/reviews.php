<?php
declare(strict_types=1);

/**
 * Reviews do Google Maps (via Apify), com cache na base de dados (tabela configuracoes, chaves cache_reviews*).
 * A cache é na BD e não em ficheiro porque o servidor da UA não deixa o PHP escrever ficheiros.
 * - cache válida 24 h;
 * - se o Apify falhar, mostra as reviews antigas e só volta a tentar 30 min depois
 *   (cada pedido demora 10–60 s e gasta créditos: não pode repetir-se a cada visita).
 */

require_once __DIR__ . '/certificados.php';
require_once __DIR__ . '/../objects/Configuracao.php';

const REVIEWS_VALIDADE_S     = 86400;   // 24 horas
const REVIEWS_ESPERA_FALHA_S = 1800;    // 30 minutos
const REVIEWS_MAX_BYTES      = 60000;   // o campo valor é TEXT (64 KB)

/** Decisão pura: 'cache' (usar o que está guardado) ou 'pedir' (ir ao Apify). */
function reviewsDecidir(bool $temCache, int $guardadoEm, int $tentativaEm, int $agora): string {
    if ($temCache && $agora - $guardadoEm < REVIEWS_VALIDADE_S) return 'cache';
    if ($agora - $tentativaEm < REVIEWS_ESPERA_FALHA_S) return 'cache';
    return 'pedir';
}

/**
 * Reviews da barbearia [$bid]: da cache ou, se for altura, do Apify.
 * [$pedir] e [$agora] só se passam nos testes (pedido falso e relógio fixo).
 */
function obterReviewsApify(PDO $pdo, string $placeId, string $apifyToken, int $bid, ?callable $pedir = null, ?int $agora = null): array {
    $agora ??= time();
    $cfg = new Configuracao($pdo, $bid);
    $c = $cfg->read();

    $cache = json_decode((string)($c['cache_reviews'] ?? ''), true);
    $mesmoLocal = ($c['cache_reviews_place'] ?? '') === $placeId;
    $cache = is_array($cache) && $mesmoLocal ? $cache : [];
    $tentativa = $mesmoLocal ? (int)($c['cache_reviews_tentativa'] ?? 0) : 0;

    if (reviewsDecidir($cache !== [], (int)($c['cache_reviews_em'] ?? 0), $tentativa, $agora) === 'cache') {
        return $cache;
    }

    // Marca a tentativa antes de pedir: as visitas seguintes não repetem o pedido enquanto este corre ou se falhar
    $cfg->save(['cache_reviews_tentativa' => (string)$agora, 'cache_reviews_place' => $placeId]);
    $novas = ($pedir ?? 'pedirReviewsApify')($placeId, $apifyToken);
    if (!is_array($novas) || $novas === []) return $cache;

    $json = json_encode($novas, JSON_UNESCAPED_UNICODE);
    while (strlen((string)$json) > REVIEWS_MAX_BYTES && count($novas) > 1) {
        array_pop($novas);
        $json = json_encode($novas, JSON_UNESCAPED_UNICODE);
    }
    $cfg->save(['cache_reviews' => (string)$json, 'cache_reviews_em' => (string)$agora]);
    return $novas;
}

/** Pede as reviews ao Apify; devolve a lista normalizada (author_name, rating, text) ou null se falhar. */
function pedirReviewsApify(string $placeId, string $apifyToken): ?array {
    $actorId = 'compass~google-maps-reviews-scraper';
    $url = "https://api.apify.com/v2/acts/{$actorId}/run-sync-get-dataset-items";

    $input = [
        'placeIds' => [$placeId],
        'maxReviews' => 20,
        'language' => 'pt-PT',
        'reviewsSort' => 'mostRelevant'
    ];

    $ch = curl_init($url);
    usarCertificados($ch);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($input));
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $apifyToken
    ]);

    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    curl_close($ch);

    if ($response === false) {
        error_log("[Apify] cURL falhou: " . $curlError);
        return null;
    }

    $items = json_decode((string)$response, true);
    if (!is_array($items) || isset($items['error'])) {
        error_log("[Apify] Erro: " . json_encode($items['error'] ?? 'resposta inválida'));
        return null;
    }

    $reviews = [];
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $texto = trim((string)($item['text'] ?? ''));
        // <br> → espaço, sem outras tags HTML, sem espaços duplos
        $texto = trim((string)preg_replace('/\s+/', ' ', strip_tags((string)preg_replace('/<br\s*\/?>/i', ' ', $texto))));
        if ($texto === '') continue;
        $reviews[] = [
            'author_name' => (string)($item['name'] ?? 'Cliente'),
            'rating'      => (int)($item['stars'] ?? 5),
            'text'        => $texto,
        ];
    }
    return $reviews === [] ? null : $reviews;
}
