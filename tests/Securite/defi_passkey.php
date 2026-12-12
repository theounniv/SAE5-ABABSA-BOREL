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

function entetesPasskey(array $reponse, string $page, string $motif): array
{
    $entetes = [];
    foreach ($reponse as $entete) {
        if (preg_match('/^Set-Cookie:\s*([^;]+)/i', $entete, $cookie) === 1) {
            $entetes[] = 'Cookie: '.$cookie[1];
        }
    }

    if ($entetes === [] || preg_match($motif, $page, $jeton) !== 1) {
        throw new RuntimeException('Le formulaire doit fournir une session et un jeton CSRF.');
    }

    $entetes[] = 'X-CSRF-Token: '.html_entity_decode($jeton[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return $entetes;
}

[$statut, $page, $reponse] = requetePasskey($base, '/connexion');
if ($statut !== 200) {
    throw new RuntimeException('La page de connexion doit être accessible.');
}
$entetes = entetesPasskey($reponse, $page, '/name="_csrf_token"\s+value="([^"]+)"/');

$routeVerification = '/connexion/passkey';
[$statut] = requetePasskey($base, $routeVerification, array_slice($entetes, 0, -1), 'POST');
if ($statut !== 403) {
    throw new RuntimeException('La vérification passkey doit refuser une demande sans jeton CSRF.');
}

[$statut] = requetePasskey($base, $routeVerification, $entetes, 'POST');
if ($statut !== 400) {
    throw new RuntimeException('La vérification passkey doit refuser une demande sans défi.');
}

$route = '/connexion/passkey/options';
[$statut] = requetePasskey($base, $route, array_slice($entetes, 0, -1), 'POST');
if ($statut !== 403) {
    throw new RuntimeException('Le défi passkey doit refuser un formulaire sans jeton CSRF.');
}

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

[$statut] = requetePasskey($base, $routeVerification, $entetes, 'POST');
if ($statut !== 401) {
    throw new RuntimeException('Un défi valide ne suffit pas pour se connecter sans justificatif.');
}

[$statut] = requetePasskey($base, $routeVerification, $entetes, 'POST');
if ($statut !== 400) {
    throw new RuntimeException('Une nouvelle tentative doit demander un nouveau défi.');
}

[$statut] = requetePasskey($base, '/espace-adherent', $entetes);
if ($statut !== 302) {
    throw new RuntimeException('Une réponse invalide ne doit pas ouvrir une session adhérent.');
}

echo "[OK] Une réponse invalide ne connecte pas et le défi ne peut pas être réutilisé.\n";

$codeAdmin = getenv('SAE5_R17_TEST_SETUP_CODE');
if ($codeAdmin === false) {
    return;
}

[$statut, $page, $reponse] = requetePasskey($base, '/initialisation-admin');
if ($codeAdmin === '') {
    if ($statut !== 404) {
        throw new RuntimeException('Sans configuration, la page d’initialisation doit rester indisponible.');
    }
    echo "[OK] Initialisation administrateur désactivée sans code configuré.\n";

    return;
}

if ($statut !== 200) {
    throw new RuntimeException('Avec un code configuré, la page d’initialisation doit être accessible.');
}
if (preg_match('/^Cache-Control:.*\bno-store\b/im', implode("\n", $reponse)) !== 1) {
    throw new RuntimeException('La page d’initialisation ne doit pas être mise en cache.');
}

$entetes = entetesPasskey($reponse, $page, '/data-csrf="([^"]+)"/');
$routeAdmin = '/initialisation-admin/passkey/options';
[$statut] = requetePasskey($base, $routeAdmin, $entetes, 'POST');
if ($statut !== 403) {
    throw new RuntimeException('L’initialisation doit refuser une demande sans code.');
}

$codeIncorrect = ($codeAdmin[0] === '0' ? '1' : '0').substr($codeAdmin, 1);
[$statut] = requetePasskey($base, $routeAdmin, [...$entetes, 'X-Code-Initialisation: '.$codeIncorrect], 'POST');
if ($statut !== 403) {
    throw new RuntimeException('Un code incorrect doit être refusé même si son format est valide.');
}

$enteteCodeAdmin = 'X-Code-Initialisation: '.$codeAdmin;
$entetesAdminSansCsrf = [...array_slice($entetes, 0, -1), $enteteCodeAdmin];
[$statut] = requetePasskey($base, $routeAdmin, $entetesAdminSansCsrf, 'POST');
if ($statut !== 403) {
    throw new RuntimeException('Un code valide ne doit pas dispenser du jeton CSRF pour demander le défi.');
}

$entetesAdmin = [...$entetes, $enteteCodeAdmin];
[$statut, $json, $reponse] = requetePasskey($base, $routeAdmin, $entetesAdmin, 'POST');
$options = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
if ($statut !== 200 || empty($options['challenge'])
    || ($options['user']['name'] ?? null) !== 'administrateur@example.test') {
    throw new RuntimeException('Un code valide doit préparer un défi réservé au compte administrateur.');
}
if (preg_match('/^Cache-Control:.*\bno-store\b/im', implode("\n", $reponse)) !== 1) {
    throw new RuntimeException('Le défi administrateur ne doit pas être mis en cache.');
}

echo "[OK] Le code valide prépare le défi administrateur et la mise en cache est interdite.\n";

$routeEnregistrement = '/initialisation-admin/passkey';
[$statut] = requetePasskey($base, $routeEnregistrement, $entetesAdminSansCsrf, 'POST');
if ($statut !== 403) {
    throw new RuntimeException('Le serveur doit aussi exiger le jeton CSRF pour enregistrer la passkey.');
}
echo "[OK] Le jeton CSRF est exigé aux deux étapes de l’inscription administrateur.\n";

[$statut, $json] = requetePasskey($base, $routeEnregistrement, $entetesAdmin, 'POST');
$reponse = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
if ($statut !== 400 || ($reponse['erreur'] ?? null) !== 'Réponse de passkey invalide.') {
    throw new RuntimeException('Le serveur doit refuser un enregistrement sans réponse de passkey.');
}

[$statut, $json] = requetePasskey($base, $routeEnregistrement, $entetesAdmin, 'POST');
$reponse = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
if ($statut !== 400 || ($reponse['erreur'] ?? null) !== 'Recommencez l’ajout de la passkey.') {
    throw new RuntimeException('Un nouvel enregistrement doit demander un nouveau défi.');
}

echo "[OK] Réponse d’inscription vide refusée et défi administrateur consommé.\n";
