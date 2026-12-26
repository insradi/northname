---
title: Integritetspolicy
version: 2026-12-25
summary: Vad vi vet om dig och varför, vem annan som får det, hur länge vi sparar det och vad du kan be oss om.
---

## Vem som ansvarar för dina uppgifter {#controller}

Personuppgiftsansvarig är :seller_name, som verkar under namnet :brand, :seller_address. I allt som gäller dina uppgifter kan du använda [supportformuläret](route:support.create) eller skriva till :seller_email.

Domänregistren svarar för sina egna register. **För .fi-registret är Traficom personuppgiftsansvarig:** vi samlar in innehavarens uppgifter för registret och behandlar dem där för Traficoms räkning. Ålands landskapsregering svarar för .ax-registret, och OVHcloud, Dynadot och varje ändelses register för de uppgifter de får. Vi är personuppgiftsansvariga för allt annat: ditt konto, beställningar, betalningar, supportärenden och våra egna loggar.

## Vad vi samlar in, och varför {#data}

| Uppgifter | Varför vi behöver dem | Rättslig grund |
|---|---|---|
| **Ditt konto:** namn, e-postadress, språk, lösenord (bara som hashvärde) och inställningar för tvåstegsverifiering | För att du ska kunna logga in och vi ska kunna betjäna dig | Avtal |
| **Domäninnehavare:** namn, organisation och FO-nummer, adress, telefon och e-post. För .fi även personbeteckning eller, för den som bor utanför Finland, födelsedatum | Registren kräver dem för att registrera och behålla en domän | Avtal, och en registrars lagstadgade skyldigheter |
| **Dina domäner:** namnservrar, DNS-poster, hälsokontroller, flyttkoder och vad som har ändrats | För att sköta domänerna och deras DNS | Avtal |
| **Namn du ber oss bevaka:** namnet, vad vi fick veta om det och när vi berättade det för dig | För att berätta när det kan registreras. Vi frågar registren bara om namnet och säger aldrig vem som vill veta | Avtal |
| **API-nycklar och webhookar,** om du använder dem: vad en nyckel får göra, när och från vilken internetadress den har använts och vad vi har skickat till dina webhookar | För att dina egna program ska kunna arbeta i ditt konto och du ska kunna se vad som gått fel | Avtal |
| **Beställningar och betalningar:** vad du beställt, fakturor, momsnummer, kontosaldo, betalningsreferenser och betalarens namn på en banköverföring | För att leverera beställningen och sköta bokföringen | Avtal, samt bokförings- och skattelagstiftning |
| **Kontroll av beställningar:** tecken på bedrägeri i en beställning (se [nedan](#decisions)) | För att stoppa bedrägerier, som kostar våra kunder och oss pengar | Vårt berättigade intresse av att förhindra bedrägeri |
| **Inbjudningar,** om du kommer genom en kunds länk eller delar din egen: vilket konto som öppnades genom vems länk, och vad det ledde till | För att båda ska få sitt saldo, och för att se när någon bjuder in sig själv (se [nedan](#decisions)) | Avtal, och vårt berättigade intresse av att förhindra bedrägeri |
| **Meddelanden:** supportärenden, anmälningar om missbruk och begäran om registreringsuppgifter | För att svara och göra något åt saken | Avtal, vårt berättigade intresse av att svara, och en registrars lagstadgade skyldigheter |
| **Säkerhetslogg:** inloggningar och ändringar, vem som gjorde dem och från vilken internetadress | För att skydda konton och domäner och utreda missbruk | Vårt berättigade intresse av säkerhet |
| **Webbplatsens logg:** vilka sidor som begärdes, när och från vilken internetadress och webbläsare. Det du söker efter finns inte där, om inte sidan misslyckas | För att hitta fel och avvärja angrepp | Vårt berättigade intresse av säkerhet |
| **Uppgift om e-post:** till vem, ämnet, när och om det kom fram, aldrig texten | För att kunna visa att de påminnelser och meddelanden som reglerna kräver har skickats | En registrars lagstadgade skyldigheter, och vårt berättigade intresse av bevis |
| **Kakor** | Bara det webbplatsen behöver för att fungera: se [Kakor](route:legal.cookies) | Nödvändigt för en tjänst du bett om |

Det mesta kommer från dig. En innehavares uppgifter kan också komma från kunden som beställer en domän åt personen eller ger personens domän till ett annat konto, och betalningsuppgifter från PayPal, vår betalningsserver eller vår bank.

Uppgifter som är markerade som obligatoriska behövs för avtalet eller enligt ett registers regler. Utan dem kan vi inte registrera domänen.

Vi säljer inga uppgifter, skickar ingen reklam, använder ingen besöksstatistik och följer dig inte på andra webbplatser. :visitors_note

:mail_note

## En människa beslutar, inte ett program {#decisions}

Ett program letar efter tecken på bedrägeri i varje beställning: en engångsadress för e-post, en stor första beställning, många beställningar eller obetalda beställningar på kort tid, en beställning från ett annat land än innehavarens, ett namn som liknar ett känt varumärke, innehavaruppgifter som också finns i andra konton, eller en rabattkod som samma innehavare eller internetadress har använt i ett annat konto. Landet räknas ut på vår egen server, och ingen annan tillfrågas om dig.

Programmet kan inte neka en beställning. Om tecknen är tillräckligt många tittar en människa på beställningen innan något registreras, och beslutar.

En sak avgör programmet självt: en inbjudan räknas inte när båda kontona har samma medlem, e-postadress, telefonnummer eller företag. Om bara internetadressen är densamma tittar en människa på saken. Om du tycker att vi har fel, [skriv till oss](route:support.create), så tittar en människa på den igen.

## Vem annan som får dina uppgifter {#recipients}

| Vem | Vad de får | Var |
|---|---|---|
| **Traficom,** för .fi | Innehavarens uppgifter, med personbeteckning eller födelsedatum | Finland |
| **Ålands landskapsregering,** för .ax | Innehavarens uppgifter | Åland, Finland |
| **OVHcloud,** för .ovh | Innehavarens uppgifter, utan personbeteckning eller födelsedatum | Frankrike |
| **Dynadot Inc,** för alla andra ändelser, och genom Dynadot ändelsens register, ett företag som förvarar säkerhetskopior av registreringar och ICANN | Innehavarens uppgifter, utan personbeteckning eller födelsedatum | USA och registrets land |
| **PayPal (Europe) S.à r.l. et Cie, S.C.A.,** om du betalar med det | Beloppet och beställningsnumret. Dina betalningsuppgifter ger du själv till PayPal | Luxemburg |
| **Vår bank,** om du betalar med banköverföring | Det som står i din överföring | EU |
| **Företaget som levererar vår e-post** | Din e-postadress och meddelandena | EU |
| **Företaget vars servrar vi hyr** | Allt lagras på servrar som bara vi administrerar | EU |
| **Förvaringen av våra säkerhetskopior** | Krypterade kopior av allt. Bara vi har nyckeln | EU |

Betalningar i bitcoin tar vi emot med vår egen betalningsserver, så inget betalföretag får dina uppgifter.

Företagen som tillhandahåller våra servrar, förvarar våra säkerhetskopior och levererar vår e-post behandlar uppgifter för vår räkning och får inte använda dem till något annat.

När någon ger en domän till en annan kund hos oss ser den kunden givarens namn samt innehavarens namn, adress, e-postadress och telefonnummer, men aldrig personbeteckning eller födelsedatum. Givaren ser e-postadressen som domänen erbjöds till. En innehavare som inte hör till något av kontona får veta det av oss med e-post.

Om du lägger till en webhook berättar vi för servern du anger vad som händer i ditt konto. Du väljer vad den får veta, och svarar för vad som händer med uppgifterna där.

När du använder vår [WHOIS-sökning](route:tools.whois) är det för de flesta ändelser din egen webbläsare som frågar registret. Registret ser då din internetadress och vilken domän du söker. För .fi, .ax och några andra frågar vår server, och registret får inte veta vem som undrar. Även våra andra verktyg frågar från vår server. Vi för ingen lista över vad som söks.

Vad de offentliga uppgifterna (WHOIS) säger om innehavaren beror på ändelsen. Registren för .fi och .ax publicerar ingenting om en privatperson. Om en organisation publicerar de namn, FO-nummer och adress, och .ax även e-postadress och telefonnummer.

För de flesta ändelser som registreras via Dynadot bestämmer du. När WHOIS-skyddet är på, vilket det är från början för en person, säger uppgifterna ingenting om innehavaren. När det är av kan alla se innehavarens namn, adress, e-postadress och telefonnummer, så en persons uppgifter görs offentliga bara om personen går med på det. Personen kan när som helst ta tillbaka det på domänens sida eller genom att skriva till oss. Några ändelser tillåter inte WHOIS-skydd: de räknas upp i [reglerna för domäner](route:domain-rules#privacy).

Vi lämnar registreringsuppgifter till myndigheter och till andra med ett lagligt skäl, så som [reglerna för domäner](route:domain-rules#requests) säger, och till domstolar och myndigheter när lagen kräver det.

## Uppgifter som lämnar EU {#transfers}

Våra servrar och säkerhetskopior finns i EU. Uppgifter lämnar EU i de här fallen:

- Om du registrerar en ändelse som säljs via Dynadot går innehavarens uppgifter till Dynadot i USA och till ändelsens register, som kan finnas i vilket land som helst. Registreringen du beställt kan inte göras utan detta (artikel 49.1 b i GDPR).
- PayPal och företaget som levererar vår e-post kan flytta uppgifter utanför EU inom sina egna koncerner. De gör det med stöd av ramen för dataskydd mellan EU och USA eller Europeiska kommissionens standardavtalsklausuler.

## Hur länge vi sparar dina uppgifter {#retention}

[[retention]]

## Hur vi skyddar dem {#security}

- Alla anslutningar till våra sidor är krypterade. Lösenord lagras bara som hashvärden, och personbeteckningar och flyttkoder krypterade.
- Bara vår egen personal har tillgång, och den behöver tvåstegsverifiering. Loggen visar vem som gjort vad.
- Anslutningen till Traficom går från en egen server.
- Säkerhetskopior krypteras innan de lämnar vår server.
- Om dina uppgifter utsätts för en allvarlig risk berättar vi det utan dröjsmål för dig och för dataombudsmannen.

## Dina rättigheter {#rights}

- **Se och ladda ner dem.** I ditt konto finns sidan [Dina uppgifter](route:account.privacy), där du laddar ner allt i en fil.
- **Rätta dem.** De flesta uppgifter kan du rätta i ditt konto. Berätta för oss om resten.
- **Få dem raderade.** [Stäng ditt konto](route:account.privacy), så tar vi bort dina uppgifter när det har gått :closed_account_time. Det som lagen kräver att vi sparar finns kvar den tid som står i tabellen ovan.
- **Invända eller begränsa.** Du kan invända mot användning som grundar sig på vårt berättigade intresse, och be oss begränsa användningen av dina uppgifter medan något utreds.
- **Ta dem med dig.** Filen du laddar ner är i ett format som andra program kan läsa.

Om du är innehavare av en domän men inte vår kund har du samma rättigheter: skriv till oss via [supportformuläret](route:support.create).

Vi svarar inom en månad, utan kostnad. Först kontrollerar vi att det är du som frågar.

Om du anser att vi behandlar dina uppgifter fel kan du klaga hos dataombudsmannen ([tietosuoja.fi](https://www.tietosuoja.fi/sv/)) eller hos dataskyddsmyndigheten i det EU-land där du bor.

## Ändringar i policyn {#changes}

Vi uppdaterar policyn när det vi gör ändras. Datumet högst upp visar versionen. Om en ändring har betydelse för dig mejlar vi dig om den.
