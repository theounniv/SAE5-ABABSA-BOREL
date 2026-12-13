<?php

declare(strict_types=1);

namespace App\Controller;

use JsonException;
use lbuchs\WebAuthn\WebAuthn;
use lbuchs\WebAuthn\WebAuthnException;
use PDO;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\UserProviderInterface;

#[Route(host: 'localhost', env: 'dev')]
final class PasskeyController extends AbstractController
{
    private const DUREE_DEFI = 120;
    private const CLE_SESSION = 'passkey.inscription';
    private const DEJA_INSCRITE = 'Une passkey est déjà enregistrée pour ce compte.';
    private const ADMIN = 'administrateur@example.test';

    public function __construct(
        #[Autowire('%env(default::SAE5_R17_ADMIN_SETUP_HASH)%')]
        private readonly ?string $empreinteInitialisation,
    ) {
    }

    #[Route('/initialisation-admin', name: 'app_initialisation_admin', methods: ['GET'])]
    public function initialiserAdmin(): Response
    {
        if ($this->empreinteInitialisation === null || $this->empreinteInitialisation === '') {
            throw $this->createNotFoundException();
        }

        return $this->render('connexion/initialisation_admin.html.twig', [], new Response(headers: ['Cache-Control' => 'no-store']));
    }

    #[Route('/espace-adherent/passkey/options', name: 'app_passkey_options', methods: ['POST'])]
    #[Route('/initialisation-admin/passkey/options', name: 'app_passkey_admin_options', defaults: ['administrateur' => true], methods: ['POST'])]
    public function options(
        Request $requete,
        #[Autowire('%kernel.secret%')] string $secret,
        #[Autowire('%kernel.project_dir%')] string $projet,
        bool $administrateur = false,
    ): JsonResponse {
        $email = $this->adresseInscription($requete, $administrateur);
        if ($email === null) {
            return $this->json(['erreur' => 'Code d’initialisation invalide.'], 403);
        }

        if (!$this->isCsrfTokenValid('ajouter_passkey', $requete->headers->get('X-CSRF-Token'))) {
            return $this->json(['erreur' => 'Jeton de formulaire invalide.'], 403);
        }
        $recherche = $this->base($projet)->prepare('SELECT 1 FROM passkeys WHERE email = ?');
        $recherche->execute([$email]);
        if ($recherche->fetchColumn() !== false) {
            return $this->json(['erreur' => self::DEJA_INSCRITE], 409);
        }

        $webauthn = new WebAuthn('Jardins de Cocagne', 'localhost', ['none'], true);
        $identifiant = hash_hmac('sha256', $email, $secret, true);
        $options = $webauthn->getCreateArgs($identifiant, $email, $email, self::DUREE_DEFI, true, true);

        $requete->getSession()->set(self::CLE_SESSION, [
            'email' => $email,
            'identifiant_adherent' => base64_encode($identifiant),
            'defi' => $webauthn->getChallenge()->getBinaryString(),
            'expiration' => time() + self::DUREE_DEFI,
        ]);

        return new JsonResponse($options->publicKey, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/espace-adherent/passkey', name: 'app_passkey_enregistrer', methods: ['POST'])]
    #[Route('/initialisation-admin/passkey', name: 'app_passkey_admin_enregistrer', defaults: ['administrateur' => true], methods: ['POST'])]
    public function enregistrer(
        Request $requete,
        #[Autowire('%kernel.project_dir%')] string $projet,
        bool $administrateur = false,
    ): JsonResponse {
        $email = $this->adresseInscription($requete, $administrateur);
        if ($email === null) {
            return $this->json(['erreur' => 'Code d’initialisation invalide.'], 403);
        }

        if (!$this->isCsrfTokenValid('ajouter_passkey', $requete->headers->get('X-CSRF-Token'))) {
            return $this->json(['erreur' => 'Jeton de formulaire invalide.'], 403);
        }
        $inscription = $requete->getSession()->remove(self::CLE_SESSION);
        if ($inscription === null || $inscription['email'] !== $email || $inscription['expiration'] <= time()) {
            return $this->json(['erreur' => 'Recommencez l’ajout de la passkey.'], 400);
        }

        try {
            $donnees = $requete->getContent();
            if (strlen($donnees) > 32768) {
                return $this->json(['erreur' => 'Réponse de passkey trop volumineuse.'], 413);
            }
            $reponse = json_decode($donnees, true, 16, JSON_THROW_ON_ERROR);
            $client = $this->decoder($reponse['clientDataJSON'] ?? null);
            $attestation = $this->decoder($reponse['attestationObject'] ?? null);
            $contexte = json_decode($client, true, 16, JSON_THROW_ON_ERROR);
            if (($contexte['origin'] ?? null) !== $this->origine() || ($contexte['crossOrigin'] ?? false) !== false) {
                return $this->json(['erreur' => 'Origine de la passkey invalide.'], 400);
            }

            $webauthn = new WebAuthn('Jardins de Cocagne', 'localhost', ['none'], true);
            $cle = $webauthn->processCreate($client, $attestation, $inscription['defi'], requireUserVerification: true);
        } catch (JsonException|WebAuthnException) {
            return $this->json(['erreur' => 'Réponse de passkey invalide.'], 400);
        }

        $ajout = $this->base($projet)->prepare('INSERT INTO passkeys (email, identifiant_adherent, identifiant, cle_publique, compteur)
            VALUES (?, ?, ?, ?, ?) ON CONFLICT DO NOTHING');
        $ajout->execute([
            $email,
            $inscription['identifiant_adherent'],
            base64_encode($cle->credentialId),
            $cle->credentialPublicKey,
            $cle->signatureCounter ?? 0,
        ]);

        if ($ajout->rowCount() === 0) {
            return $this->json(['erreur' => self::DEJA_INSCRITE], 409);
        }

        return $this->json(['enregistree' => true], 201);
    }

    #[Route('/connexion/passkey', name: 'app_connexion_passkey_verifier', methods: ['POST'])]
    public function verifierConnexion(
        Request $requete,
        Security $securite,
        #[Autowire(service: 'security.user.provider.concrete.users_in_memory')] UserProviderInterface $utilisateurs,
        #[Autowire('%kernel.project_dir%')] string $projet,
    ): JsonResponse {
        if (!$this->isCsrfTokenValid('authenticate', $requete->headers->get('X-CSRF-Token'))) {
            return $this->json(['erreur' => 'Jeton de formulaire invalide.'], 403);
        }

        $defi = $requete->getSession()->remove('passkey.connexion');
        if ($defi === null || $defi['expiration'] <= time()) {
            return $this->json(['erreur' => 'Recommencez la connexion avec votre passkey.'], 400);
        }

        $refus = ['erreur' => 'Passkey non reconnue.'];
        try {
            $contenu = $requete->getContent();
            if (strlen($contenu) > 32768) {
                return $this->json($refus, 413);
            }

            $justificatif = json_decode($contenu, true, 16, JSON_THROW_ON_ERROR);
            $identifiant = base64_encode($this->decoder($justificatif['rawId'] ?? null));
            $reponse = $justificatif['response'] ?? null;
            $adherent = base64_encode($this->decoder($reponse['userHandle'] ?? null));
            $client = $this->decoder($reponse['clientDataJSON'] ?? null);
            $contexte = json_decode($client, true, 16, JSON_THROW_ON_ERROR);
            if (($contexte['origin'] ?? null) !== $this->origine() || ($contexte['crossOrigin'] ?? false) !== false) {
                return $this->json($refus, 401);
            }

            $base = $this->base($projet);
            $recherche = $base->prepare('SELECT email, cle_publique, compteur FROM passkeys
                WHERE identifiant = ? AND identifiant_adherent = ?');
            $recherche->execute([$identifiant, $adherent]);
            $cle = $recherche->fetch(PDO::FETCH_ASSOC);
            if ($cle === false) {
                return $this->json($refus, 401);
            }

            $compteur = (int) $cle['compteur'];
            $webauthn = new WebAuthn('Jardins de Cocagne', 'localhost', ['none'], true);
            $webauthn->processGet(
                $client,
                $this->decoder($reponse['authenticatorData'] ?? null),
                $this->decoder($reponse['signature'] ?? null),
                $cle['cle_publique'],
                $defi['defi'],
                $compteur,
                requireUserVerification: true,
            );

            $utilisateur = $utilisateurs->loadUserByIdentifier($cle['email']);
            $miseAJour = $base->prepare('UPDATE passkeys SET compteur = ? WHERE identifiant = ? AND compteur = ?');
            $miseAJour->execute([$webauthn->getSignatureCounter() ?? $compteur, $identifiant, $compteur]);
            if ($miseAJour->rowCount() !== 1) {
                return $this->json($refus, 401);
            }

            $securite->login($utilisateur, 'form_login', 'main');
        } catch (JsonException|WebAuthnException|AuthenticationException) {
            return $this->json($refus, 401);
        }

        return $this->json(['destination' => $this->generateUrl('app_espace_adherent')]);
    }

    private function origine(): string
    {
        return 'http://localhost:'.($_ENV['APP_PORT'] ?? $_SERVER['APP_PORT'] ?? '8000');
    }

    private function adresseInscription(Request $requete, bool $administrateur): ?string
    {
        if (!$administrateur) {
            $this->denyAccessUnlessGranted('ROLE_ADHERENT');

            return $this->getUser()->getUserIdentifier();
        }

        $code = $requete->headers->get('X-Code-Initialisation', '');
        if ($this->empreinteInitialisation === null || preg_match('/\A[0-9a-f]{64}\z/', $code) !== 1
            || !hash_equals($this->empreinteInitialisation, hash('sha256', $code))) {
            return null;
        }

        return self::ADMIN;
    }

    private function base(string $projet): PDO
    {
        $base = new PDO('sqlite:'.$projet.'/var/passkeys/adherents.sqlite');
        $base->exec('CREATE TABLE IF NOT EXISTS passkeys (
            email TEXT PRIMARY KEY NOT NULL,
            identifiant_adherent TEXT NOT NULL,
            identifiant TEXT UNIQUE NOT NULL,
            cle_publique TEXT NOT NULL,
            compteur INTEGER NOT NULL
        )');

        return $base;
    }

    private function decoder(mixed $valeur): string
    {
        $octets = is_string($valeur) ? base64_decode(strtr($valeur, '-_', '+/'), true) : false;
        if ($octets === false || $octets === '') {
            throw new JsonException('Donnée de passkey invalide.');
        }

        return $octets;
    }
}
