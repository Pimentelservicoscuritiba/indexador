<?php
/**
 * Google Indexing API Bulk Indexer - Multi-Account Version
 * pimentelservicos.app.br
 */

$sitemap_url = 'https://pimentelservicos.app.br/sitemap.xml';

// Pega as credenciais das variáveis de ambiente
$creds_json1 = getenv('GOOGLE_CREDENTIALS_1');
$creds_json2 = getenv('GOOGLE_CREDENTIALS_2');

$accounts = array_filter([$creds_json1, $creds_json2]);

if (empty($accounts)) {
    die("Erro: Nenhuma credencial configurada (GOOGLE_CREDENTIALS_1 ou 2).\n");
}

function base64url_encode($data) {
    return str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($data));
}

function get_google_access_token($json_string) {
    $json = json_decode($json_string, true);
    if (!$json) return null;
    
    $private_key = $json['private_key'];
    $client_email = $json['client_email'];

    $header = base64url_encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
    $now = time();
    $payload = base64url_encode(json_encode([
        'iss' => $client_email,
        'sub' => $client_email,
        'aud' => 'https://oauth2.googleapis.com/token',
        'iat' => $now,
        'exp' => $now + 3600,
        'scope' => 'https://www.googleapis.com/auth/indexing'
    ]));

    $signature = '';
    openssl_sign("$header.$payload", $signature, $private_key, 'SHA256');
    $jwt = "$header.$payload." . base64url_encode($signature);

    $ch = curl_init('https://oauth2.googleapis.com/token');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion' => $jwt
    ]));

    $response = curl_exec($ch);
    curl_close($ch);
    $data = json_decode($response, true);

    return $data['access_token'] ?? null;
}

function send_indexing_request($url, $access_token) {
    $ch = curl_init('https://indexing.googleapis.com/v3/urlNotifications:publish');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $access_token
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode([
        'url' => $url,
        'type' => 'URL_UPDATED'
    ]));

    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['code' => $http_code, 'body' => json_decode($response, true)];
}

echo "--- Iniciando Indexador Multi-Conta (GitHub Actions) ---\n";
echo "Lendo sitemap: $sitemap_url\n";

$sitemap_content = file_get_contents($sitemap_url);
if (!$sitemap_content) die("Erro ao ler sitemap.\n");

$xml = simplexml_load_string($sitemap_content);
$urls = [];
$namespaces = $xml->getDocNamespaces();
if (isset($namespaces[''])) {
    $xml->registerXPathNamespace('s', $namespaces['']);
    $nodes = $xml->xpath('//s:loc');
} else {
    $first_ns = reset($namespaces);
    $xml->registerXPathNamespace('s', $first_ns);
    $nodes = $xml->xpath('//s:loc');
}

foreach ($nodes as $loc) {
    $urls[] = (string)$loc;
}

$total_urls = count($urls);
echo "Total de URLs encontradas: $total_urls\n";
echo "Contas configuradas: " . count($accounts) . "\n\n";

$current_account_index = 0;
$urls_processed_this_account = 0;
$total_processed = 0;
$limit_per_account = 200;

$token = get_google_access_token($accounts[$current_account_index]);

foreach ($urls as $url) {
    if (!$token) {
        echo "Erro ao obter token para a conta " . ($current_account_index + 1) . ". Pulando para próxima...\n";
        $urls_processed_this_account = $limit_per_account; // Força troca
    } else {
        $result = send_indexing_request($url, $token);
        echo "[$total_processed] Conta " . ($current_account_index + 1) . " | Status: " . $result['code'] . " | URL: $url\n";
        $total_processed++;
        $urls_processed_this_account++;
    }

    // Troca de conta se atingir o limite de 200
    if ($urls_processed_this_account >= $limit_per_account) {
        $current_account_index++;
        if ($current_account_index >= count($accounts)) {
            echo "\nLimite total de todas as contas atingido.\n";
            break;
        }
        echo "\n--- Trocando para a Conta " . ($current_account_index + 1) . " ---\n";
        $token = get_google_access_token($accounts[$current_account_index]);
        $urls_processed_this_account = 0;
    }
    
    usleep(100000); // 0.1s
}

echo "\nProcessamento concluído. Total de URLs enviadas: $total_processed\n";
?>
