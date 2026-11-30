<?php

declare(strict_types=1);

$base = rtrim(getenv('BASE_URL') ?: 'http://localhost:8000', '/');

function requetePasskey(string $base, string $route, array $entetes = [], string $methode = 'GET'): array
{
    $contexte = stream_context_create(['http' => [
        'method' => $methode,
        'header' => $entetes,
        'ignore_errors' => true,
        'timeout' => 5,
    ]]);
    $corps = file_get_contents($base.$route, false, $contexte);
    $reponse = $http_response_header ?? [];
    if ($corps === false || preg_match('/^HTTP\/\S+ (\d{3})/', $reponse[0] ?? '', $code) !== 1) {
        throw new RuntimeException("Aucune réponse HTTP sur $route.");
    }

    return [(int) $code[1], $corps, $reponse];
}

[$statut, $page, $reponse] = requetePasskey($base, '/connexion');
$entetes = [];
foreach ($reponse as $entete) {
    if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $entete, $cookie) === 1) {
        $entetes[] = 'Cookie: '.$cookie[1];
    }
}
if ($statut !== 200 || preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $page, $jeton) !== 1 || $entetes === []) {
    throw new RuntimeException('Le formulaire doit fournir une session et un jeton CSRF.');
}

$route = '/connexion/passkey/options';
[$statut] = requetePasskey($base, $route, $entetes, 'POST');
if ($statut !== 403) {
    throw new RuntimeException('Le défi passkey doit refuser un formulaire sans jeton CSRF.');
}

$entetes[] = 'X-CSRF-Token: '.html_entity_decode($jeton[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
for ($i = 0; $i < 2; ++$i) {
    [$statut, $json, $reponse] = requetePasskey($base, $route, $entetes, 'POST');
    $options = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    $defi = $options['challenge'] ?? '';
    if ($statut !== 200 || $defi === '' || ($options['userVerification'] ?? null) !== 'required'
        || !str_contains(strtolower(implode("\n", $reponse)), 'no-store') || $defi === ($precedent ?? null)) {
        throw new RuntimeException('Chaque demande doit fournir un nouveau défi sans mise en cache et exiger la vérification de l’utilisateur.');
    }
    $precedent = $defi;
}

echo "[OK] Le défi passkey exige un jeton CSRF et change à chaque demande.\n";
