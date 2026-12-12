const bouton = document.querySelector('#connexion-passkey');
const resultat = document.querySelector('#resultat-connexion-passkey');

bouton.addEventListener('click', async () => {
    if (!window.PublicKeyCredential?.parseRequestOptionsFromJSON || !navigator.credentials?.get) {
        resultat.textContent = 'Ce navigateur ne prend pas en charge la connexion par passkey.';
        return;
    }

    bouton.disabled = true;
    let connexionReussie = false;
    resultat.textContent = 'Suivez les instructions de votre navigateur.';
    const entetes = { 'X-CSRF-Token': bouton.dataset.csrf };
    const erreurConnexion = 'Connexion par passkey impossible. Les adhérents peuvent aussi utiliser leur mot de passe.';

    try {
        const options = await fetch(bouton.dataset.options, { method: 'POST', headers: entetes });
        if (!options.ok) {
            throw new Error(erreurConnexion);
        }

        const publicKey = PublicKeyCredential.parseRequestOptionsFromJSON(await options.json());
        const justificatif = await navigator.credentials.get({ publicKey });
        if (justificatif === null) {
            resultat.textContent = 'Aucune passkey sélectionnée.';
            return;
        }

        const verification = await fetch(bouton.dataset.verification, {
            method: 'POST',
            headers: { ...entetes, 'Content-Type': 'application/json' },
            body: JSON.stringify(justificatif),
        });

        if (!verification.ok) {
            throw new Error(erreurConnexion);
        }

        const { destination } = await verification.json();
        if (typeof destination !== 'string' || destination.trim() === '') {
            throw new Error(erreurConnexion);
        }

        window.location.assign(destination);
        connexionReussie = true;
    } catch (erreur) {
        resultat.textContent = erreur.name === 'NotAllowedError' ? 'Connexion par passkey annulée.' : erreurConnexion;
    } finally {
        bouton.disabled = connexionReussie;
    }
});
