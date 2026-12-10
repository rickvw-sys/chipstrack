<?php
// ===== Chipstrack server-instellingen (VOORBEELD) =====
// Kopieer dit bestand naar config.php op de server en vul het in. config.php staat NIET in GitHub.
// Vul hieronder de gegevens van je database in (Plesk > Databases > Verbindingsinformatie).

const DB_HOST = 'localhost';
const DB_PORT = 3306;
const DB_NAME = 'rickvw_';
const DB_USER = 'VUL_HIER_DE_DATABASEGEBRUIKER_IN';
const DB_PASS = 'VUL_HIER_HET_WACHTWOORD_IN';

// Adres van je app, zonder / aan het eind. Wordt gebruikt in e-mails (bevestigen, wachtwoord vergeten).
const SITE_URL = 'https://app.chipstrack.nl';

// Afzender van de e-mails. Gebruik een adres op je eigen domein, anders komen mails vaak in de spam.
const MAIL_FROM = 'Chipstrack <noreply@chipstrack.nl>';

// Moeten nieuwe gebruikers eerst hun e-mailadres bevestigen voordat ze kunnen inloggen? (zoals bij Supabase)
const REQUIRE_EMAIL_CONFIRM = true;

// Sleutels voor pushmeldingen (nieuw aangemaakt; de publieke sleutel staat ook in index.html).
// Houd de privésleutel geheim.
const VAPID_SUBJECT = 'mailto:info@chipstrack.nl';
const VAPID_PUBLIC  = 'VUL_HIER_DE_PUBLIEKE_SLEUTEL_IN';
const VAPID_PRIVATE_PEM = <<<PEM
VUL_HIER_DE_PRIVESLEUTEL_IN
PEM;
