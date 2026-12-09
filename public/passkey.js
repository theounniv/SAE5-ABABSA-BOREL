const bouton = document.querySelector('#ajouter-passkey');
const resultat = document.querySelector('#resultat-passkey');
const formulaireAdmin = document.querySelector('#formulaire-initialisation-admin');

(formulaireAdmin ?? bouton).addEventListener(formulaireAdmin ? 'submit' : 'click', async (evenement) => {
    evenement.preventDefault();
    if (bouton.disabled) {
        return;
    }

    if (!window.PublicKeyCredential?.parseCreationOptionsFromJSON || !navigator.credentials?.create) {
        resultat.textContent = 'Ce navigateur ne prend pas en charge l’ajout de passkeys.';
        return;
    }

    const code = document.querySelector('#code-initialisation');
    const codeInitialisation = code?.value.trim();
    if (code && !/^[0-9a-f]{64}$/.test(codeInitialisation)) {
        resultat.textContent = 'Saisissez le code d’initialisation affiché dans le terminal.';
        code.focus();
        return;
    }

    bouton.disabled = true;
    let passkeyEnregistree = false;
    resultat.textContent = 'Suivez les instructions de votre navigateur.';
    const erreurSession = 'Reconnectez-vous avant d’ajouter une passkey.';
    const entetes = { 'X-CSRF-Token': bouton.dataset.csrf };
    if (code) {
        entetes['X-Code-Initialisation'] = codeInitialisation;
    }

    try {
        const options = await fetch(bouton.dataset.options, { method: 'POST', headers: entetes });
        if (options.redirected) {
            throw new Error(erreurSession);
        }

        const donneesOptions = await options.json().catch(() => null);
        if (!options.ok || donneesOptions === null) {
            throw new Error(donneesOptions?.erreur ?? 'Impossible de préparer l’ajout de la passkey.');
        }

        const publicKey = PublicKeyCredential.parseCreationOptionsFromJSON(donneesOptions);
        const identifiant = await navigator.credentials.create({ publicKey });
        if (identifiant === null) {
            resultat.textContent = 'Aucune passkey n’a été créée.';
            return;
        }

        const { response } = identifiant.toJSON();
        const enregistrement = await fetch(bouton.dataset.enregistrement, {
            method: 'POST',
            headers: { ...entetes, 'Content-Type': 'application/json' },
            body: JSON.stringify(response),
        });

        if (enregistrement.redirected) {
            throw new Error(erreurSession);
        }

        const reponse = await enregistrement.json().catch(() => null);
        if (enregistrement.status !== 201 || reponse?.enregistree !== true) {
            throw new Error(reponse?.erreur ?? 'Impossible d’enregistrer la passkey.');
        }

        passkeyEnregistree = true;
        if (code) {
            code.value = '';
            resultat.textContent = 'Passkey enregistrée. Revenez à la connexion pour l’utiliser.';
        } else {
            resultat.textContent = 'Passkey enregistrée.';
        }
    } catch (erreur) {
        resultat.textContent = erreur.name === 'NotAllowedError' ? 'Ajout de la passkey annulé.' : erreur.message;
    } finally {
        bouton.disabled = passkeyEnregistree;
    }
});
