# Driftsättning på STRATO

1. Följ projektets driftsättningsrutin i `docs/DEPLOYMENT.md` där den finns. Verifiera domänens dokumentrot och HTTPS, PHP 8+, `pdo_mysql` och `curl`, utgående HTTPS, SFTP och databasvärden i kundpanelen. Ta backup av produktionsfiler, databas och privat konfiguration. Testa installation och återställning på separat staging först. [STRATO:s PHP-dokumentation](https://www.strato.se/faq/webbhotell/med-vilka-moduler-aer-PHP-tillgaengligt-hos-strato/).
2. Skapa en tom databas för appen och importera `schema.sql` via phpMyAdmin. Appens DB-konto behöver `SELECT`, `INSERT`, `UPDATE` och `DELETE` på de tre tabellerna. Använd värd och port från kundpanelen. SQL-filen förvaras utanför dokumentroten.
3. Skapa `kaltofixit-private/admin-agent/config.php` som syskon till dokumentroten enligt trädet, med `config.example.php` som mall. Fyll i DB-värden och generera två olika slumphemligheter på minst 32 tecken för `CRON_SECRET` respektive `ADMIN_SETUP_SECRET`. Ett exempel är `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`. Begränsa åtkomst till ägaren och PHP-processen. Den ignorerade `admin-agent/config.php` i repot används bara vid lokal testning.
4. Ladda upp `.htaccess`, `index.php`, `db.php`, `cron.php`, `discovery.php`, `manifest.json`, `sw.js`, `icon-192.png` och `icon-512.png` till `/admin-agent/` via SFTP. Kontrollera att `/assets/kaltofixit-logo.jpg` och `/assets/manrope.woff2` serveras från webbplatsens tillgångar. Om de saknas, ladda upp dem tillsammans med `manrope-OFL.txt` från leveransens `assets`-katalog eller från webbplatsens bygge.

   ```text
   release/
   ├── public/                 (HTTPS-dokumentrot för kaltofixit.se)
   │   ├── admin-agent/
   │   └── assets/
   └── kaltofixit-private/
       └── admin-agent/
           └── config.php
   ```

5. Öppna `https://kaltofixit.se/admin-agent/`, ange installationskoden och skapa lösenordet. Bekräfta utloggning och inloggning. Kontrollera att direktanrop till konfiguration, SQL och `db.php` ger 403 eller 404. Prova service worker och hemskärmsinstallation i Chrome och Safari över HTTPS. Administrationsvyer och loggar hämtas online.
6. Spara API-nycklar och verifiera avsändar- och svarsadresserna i Inställningar. Ändra den förifyllda systemprompten så att den beskriver aktuella tjänster. Låt `SEND_EMAIL` vara avstängt tills testflödet, domänverifieringen och svarshanteringen är kontrollerade. Registrera uttryckligt samtycke per mottagare. Markera inkomna svar eller avregistreringar i panelen före nästa körning. Den här versionen läser ingen inkorg. [Resends villkor för mottagarlistor](https://resend.com/legal/acceptable-use).
7. Håll `PLACES_STORAGE_LICENSED` avstängt med Googles standardvillkor. Aktivera bara om licensen uttryckligen medger lagring av de fält appen importerar och tillämpliga krav på presentation och integritet är uppfyllda. Sökningen läser tre träffar per uppdrag och körning för att begränsa körtiden på delat webbhotell. [Google Places regler för lagring och tillskrivning](https://developers.google.com/maps/documentation/places/web-service/policies).
8. Kör motorn från kontrollpanelen. Testa schemaläggningen med en timvis HTTPS GET till `https://kaltofixit.se/admin-agent/cron.php?key=<CRON_SECRET>`. Använd STRATO:s schemaläggare om abonnemanget erbjuder timvis körning, annars en betrodd HTTPS-schemaläggare som kan skydda hela URL:en. Förvara nyckeln och URL:en utanför Git. Begränsa åtkomst till åtkomstloggarna eftersom frågesträngen kan loggas. Verifiera att fel nyckel ger 403, att loggen avslutas och att nästa körning verkligen sker. Loggströmning i panelen kan fördröjas av webbhotellets buffring. [STRATO:s information om cron](https://www.strato.de/faq/hosting/so-einfach-richten-sie-ihre-cron-jobs-ein/).
9. Vid återställning, pausa cron och stäng av utskick först. Återställ appfilerna från föregående release. Stäm av Resends logg mot databasen före återläsning så att redan skickade mejl inte går ut igen. Ett påbörjat utskick sparar samma anropsdata och idempotensnyckel under automatiska omförsök. Efter 23 timmar stannar automatiska omförsök för posten. Kontrollera då Resends logg och rätta leadens status innan eventuell manuell åtgärd.

## Automatisk företagssökning

OpenStreetMap-sökningen hämtar öppna företagsuppgifter via Overpass, licens ODbL. Den läser ett uppdrag per körning. Ett lyckat uppdrag väntar ett dygn före nästa sökning. Vid leverantörsfel används en reservserver. Gör ett nytt manuellt försök efter två minuter med **Kör företagssökning** för att söka utan mejlutskick. Fältet Ort avser en svensk kommun. Uppsala är avgränsat till tätorten med omnejd för att hålla körtiden nere. Sökningen sparar högst tre nya företag per körning samt webbplats och generell företagsadress när de finns. Täckningen beror på hur området är kartlagt. Källan anges på importerade leads. [OpenStreetMaps licens](https://www.openstreetmap.org/copyright) · [Dresel Overpass](https://ovp.dresel.systems/) · [Private.coffee Overpass](https://overpass.private.coffee/).

I `Alkakalto/kaltofixit` kör huvudgrenen företagssökningen via `.github/workflows/lead-discovery.yml`. Arbetsflödet får en kortlivad GitHub OIDC-token och anropar produktionsmotorns separata sökläge med POST. Sökningen kräver inga API-nycklar och skickar inga säljmejl. GitHub kan pausa schemalagda körningar efter 60 dagars inaktivitet i publika repon. Kontrollera fliken Actions för senaste körning. Sätt `OSM_DISCOVERY_ENABLED` till `false` i den privata konfigurationen för att pausa sökningen på servern. [GitHub Actions om schemaläggning](https://docs.github.com/en/actions/reference/workflows-and-actions/events-that-trigger-workflows#schedule).

## Verifierat lokalt

PHP-syntax och upprepad schemaimport i MariaDB passerade. Chrome verifierade inloggning, CSRF, leadstatus, samtycke, avregistrering och cron med simulerade svar från Google Places, OpenAI och Resend. Ett simulerat leverantörsfel följdes av ett omförsök med samma idempotensnyckel. Uppföljningen verifierades före och efter fyradagarsgränsen. Åtta tillgänglighetskontroller passerade i Chrome vid 390 och 1440 pixels bredd. WebKit verifierade inloggningsvyn och service workern. Fysisk hemskärmsinstallation, riktiga API-anrop och cron på STRATO återstår.

OpenStreetMap-importen verifierades i MariaDB med syntetiska träffar, inklusive källmarkering och dubblettkontroll. Lokalt verifierades också giltig OIDC-signatur och avvisning av tokens med fel mål, repo, arbetsflöde, signatur eller utgångstid. I produktion sparade **Kör företagssökning** en VVS-träff i Uppsala via Dresel Overpass. Träffen visades under **Senaste leads** med status **Saknar e-post**.
