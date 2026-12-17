# SAÉ 5 — Jardins de Cocagne

Rayane ABABSA et Théo BOREL · BUT 3 Informatique · 2026–2027

## Démarrer la démonstration locale

Dans `.env`, modifier `APP_PORT` si le port 8000 est déjà utilisé. Les adresses ci-dessous utilisent la valeur par défaut. Avec une autre valeur, remplacer 8000 par le port choisi, y compris pour les passkeys sur `localhost`.

Depuis la racine du dépôt, démarrer Docker avec Docker Compose v2. Les dossiers de code, de configuration et de vues sont montés depuis les sources.

```sh
docker compose up --build -d app
```

## Démarrer depuis l’image publiée

Le workflow publie l’image sur GitHub Container Registry après les vérifications d’un push sur `main`. Dans `.env`, renseigner `APP_PORT` et, si nécessaire, adapter `SAE5_IMAGE` à l’adresse de l’image publiée. Le registre doit être accessible au compte qui lance le projet.

```powershell
$env:APP_SECRET = [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(32)).ToLowerInvariant()
docker compose -f compose.production.yaml pull
docker compose -f compose.production.yaml up -d
```

Ce mode utilise l’image téléchargée sans construire le projet et démarre Symfony en mode production. Les comptes restent des comptes de démonstration configurés avec les variables ci-dessous. Conserver la même valeur de APP_SECRET entre les redémarrages pour garder les passkeys utilisables.

Pour préparer les comptes de démonstration dans ce mode, remplacer chaque commande `docker compose` des sections de connexion ci-dessous par `docker compose -f compose.production.yaml`. Dans le même terminal, conserver le secret déjà généré, puis choisir un mot de passe et redémarrer le service :

```powershell
$env:SAE5_R17_DEMO_PASSWORD = Read-Host 'Mot de passe de démonstration' -MaskInput
$env:SAE5_R17_DEMO_PASSWORD_HASH = (docker compose -f compose.production.yaml run --rm --no-deps -T --env SAE5_R17_DEMO_PASSWORD app php -r 'echo password_hash(getenv($argv[1]), PASSWORD_DEFAULT);' SAE5_R17_DEMO_PASSWORD).Trim()
docker compose -f compose.production.yaml up -d
```

Ouvrir [l’accueil](http://127.0.0.1:8000/). Les tournées et le calendrier restent accessibles sans connexion et utilisent des données de démonstration. Les résultats de formulaire ne sont pas conservés après la fermeture de la page.

## R15 — Organisation des tournées

Ouvrir [les tournées](http://127.0.0.1:8000/tournees), garder l’exemple et cliquer sur **Calculer les tournées**. Les tournées affichent pour chaque véhicule les paniers affectés, les dépôts dans l’ordre de visite et la distance estimée à vol d’oiseau, retour au chargement compris.

Le calcul propose une répartition que l’on peut modifier dans le champ **Dépôts affectés aux véhicules**, avec une ligne au format `dépôt;véhicule`. Cliquer sur **Vérifier la répartition manuelle** pour contrôler la proposition. Par exemple, avec les données d’origine, cette répartition est valide.

```text
1;1
2;1
3;2
4;2
```

La répartition automatique peut laisser un dépôt sans véhicule même si une solution existe. La liste des dépôts non affectés permet de repérer ce cas et de proposer une correction manuelle.

## R16 — Calendrier de livraison

Ouvrir [le calendrier](http://127.0.0.1:8000/calendrier). Par exemple, choisir l’année **2027**, la tournée **Mercredi matin**, le **mercredi**, une semaine de départ **impaire** et saisir `1,31,32` pour les semaines fermées. Cliquer sur **Générer le calendrier** avec **25**, puis **20** et **17** livraisons. Vérifier que le nombre de dates placées correspond au nombre demandé.

Le calendrier tient compte des jours fériés et des semaines fermées. Pour déplacer une livraison, modifier une date dans la colonne **Date retenue** puis cliquer sur **Vérifier les dates**. La colonne **Date prévue** indique le point de départ de la vérification.

## R17 — Connexion de démonstration

Le compte `adherent@example.test` est disponible en mode `dev`. Dans PowerShell 7, choisir un mot de passe réservé à cette démonstration et démarrer l’application avec son hachage.

```powershell
docker compose build app
$env:APP_SECRET = (docker compose run --rm --no-deps -T app php -r 'echo bin2hex(random_bytes(32));').Trim()
$env:SAE5_R17_DEMO_PASSWORD = Read-Host 'Mot de passe de démonstration' -MaskInput
$env:SAE5_R17_DEMO_PASSWORD_HASH = (docker compose run --rm --no-deps -T --env SAE5_R17_DEMO_PASSWORD app php -r 'echo password_hash(getenv($argv[1]), PASSWORD_DEFAULT);' SAE5_R17_DEMO_PASSWORD).Trim()
docker compose up -d app
```

Depuis [l’accueil](http://127.0.0.1:8000/), cliquer sur **Connexion adhérent** et saisir l’adresse de démonstration et le mot de passe choisi. Dans le même terminal, lancer le test du parcours.

```powershell
docker compose run --rm --no-deps -T --volume "./tests:/app/tests:ro" --env BASE_URL=http://app:80 --env SAE5_R17_DEMO_PASSWORD app php tests/Securite/connexion_adherent.php
```

Pour vérifier qu’un administrateur ne peut pas se connecter par mot de passe, lancer une instance de test à partir du terminal configuré ci-dessus. Cette instance associe le mot de passe de démonstration au compte administrateur pour vérifier que Symfony le refuse.

```powershell
docker compose run -d --no-deps --name sae5-test-admin-r17 --volume "./tests/Securite/administrateur_test.yaml:/app/config/packages/administrateur_test.yaml:ro" app
docker compose run --rm --no-deps -T --volume "./tests:/app/tests:ro" --env BASE_URL=http://sae5-test-admin-r17:80 --env SAE5_R17_DEMO_PASSWORD --env SAE5_R17_TEST_ADMIN=1 app php tests/Securite/connexion_adherent.php
docker rm -f sae5-test-admin-r17
```

### Enregistrer une passkey de démonstration

Se connecter depuis [localhost](http://localhost:8000/connexion), puis cliquer sur **Ajouter une passkey** dans l’espace adhérent. Le volume Docker `passkeys` conserve une clé publique par compte de démonstration. Lors de la prochaine connexion, ouvrir la même adresse dans le navigateur qui possède la passkey et cliquer sur **Se connecter avec une passkey**. Le mot de passe reste disponible.

### Initialiser la première passkey administrateur

Le compte local administrateur ne possède pas de mot de passe. Pour la première inscription, générer un code aléatoire et transmettre uniquement son empreinte au conteneur. Garder la même valeur de APP_SECRET que pour le démarrage.

```powershell
$code = (docker compose run --rm --no-deps -T app php -r 'echo bin2hex(random_bytes(32));').Trim()
$env:SAE5_R17_ADMIN_SETUP_HASH = [Convert]::ToHexString([Security.Cryptography.SHA256]::HashData([Text.Encoding]::UTF8.GetBytes($code))).ToLowerInvariant()
docker compose up -d --force-recreate app
$code
```

Ouvrir [l’initialisation](http://localhost:8000/initialisation-admin), saisir le code affiché dans le terminal local et enregistrer la passkey. Revenir ensuite sur la page de connexion et utiliser la passkey. La page d’initialisation ne permet pas de remplacer une clé existante.

## Lancer les vérifications

Depuis la racine du dépôt, laisser l’application démarrée et lancer les quatre scripts suivants. Docker monte le dossier `tests` en lecture seule et utilise les dépendances déjà installées dans l’image.

```sh
docker compose run --rm --no-deps --volume "./tests:/app/tests:ro" app php tests/Tournee/repartition_paniers.php
docker compose run --rm --no-deps --volume "./tests:/app/tests:ro" app php tests/Tournee/organisation_tournees.php
docker compose run --rm --no-deps --volume "./tests:/app/tests:ro" app php tests/Calendrier/calendrier_livraisons.php
docker compose run --rm --no-deps --volume "./tests:/app/tests:ro" --env BASE_URL=http://app:80 app php tests/smoke.php
```

### Vérifier le défi passkey

Depuis PowerShell 7, avec l’application démarrée sans code d’initialisation, exécuter le test suivant. Il contrôle le jeton CSRF, le renouvellement du défi et l’indisponibilité de la page d’initialisation administrateur.

```powershell
Get-Content -Raw tests/Securite/defi_passkey.php | docker compose exec -T --env BASE_URL=http://localhost:80 --env SAE5_R17_TEST_SETUP_CODE= app php
```

Si l’instance a été démarrée avec l’empreinte de `$code`, utiliser le même terminal pour vérifier que ce code permet de demander un défi administrateur.

```powershell
Get-Content -Raw tests/Securite/defi_passkey.php | docker compose exec -T --env BASE_URL=http://localhost:80 --env "SAE5_R17_TEST_SETUP_CODE=$code" app php
```

Le [workflow GitHub Actions](.github/workflows/verifications.yml) reconstruit l’image, exécute les tests de l’application et le test passkey avec et sans code d’initialisation, puis vérifie les dépendances avec `composer audit`. Il se lance sur les demandes de fusion vers `main` et les mises à jour de `main`.

## Arrêter

```sh
docker compose down
```
