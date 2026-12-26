---
title: Tietosuojaseloste
version: 2026-12-25
summary: Mitä tiedämme sinusta ja miksi, kuka muu saa tiedot, kauanko säilytämme ne ja mitä voit meiltä pyytää.
---

## Kuka vastaa tiedoistasi {#controller}

Rekisterinpitäjä on :seller_name, joka toimii nimellä :brand, :seller_address. Kaikissa tietojasi koskevissa asioissa käytä [tukilomaketta](route:support.create) tai kirjoita osoitteeseen :seller_email.

Verkkotunnusrekisterit vastaavat omista rekistereistään. **.fi-rekisterin rekisterinpitäjä on Traficom:** keräämme haltijan tiedot sitä varten ja käsittelemme niitä siellä Traficomin puolesta. Ahvenanmaan maakunnan hallitus vastaa .ax-rekisteristä, ja OVHcloud, Dynadot ja kunkin päätteen rekisteri vastaavat saamistaan tiedoista. Me olemme rekisterinpitäjä kaikessa muussa: tilissäsi, tilauksissa, maksuissa, tukipyynnöissä ja omissa lokeissamme.

## Mitä tietoja keräämme ja miksi {#data}

| Tiedot | Mihin tarvitsemme niitä | Peruste |
|---|---|---|
| **Tilisi:** nimi, sähköpostiosoite, kieli, salasana (vain tiivisteenä) ja kaksivaiheisen tunnistautumisen asetukset | Jotta voit kirjautua ja voimme palvella sinua | Sopimus |
| **Verkkotunnusten haltijat:** nimi, organisaatio ja Y-tunnus, osoite, puhelin ja sähköposti. .fi-tunnuksissa myös henkilötunnus tai ulkomailla asuvilta syntymäaika | Rekisterit vaativat ne verkkotunnuksen rekisteröimiseen ja pitämiseen | Sopimus ja verkkotunnusvälittäjän lakisääteiset velvollisuudet |
| **Verkkotunnuksesi:** nimipalvelimet, DNS-tietueet, kuntotarkistukset, siirtokoodit ja tehdyt muutokset | Verkkotunnusten ja niiden DNS:n ylläpitoon | Sopimus |
| **Nimet, joita pyydät meitä seuraamaan:** nimi, mitä saimme siitä selville ja milloin kerroimme sinulle | Jotta voimme kertoa, kun nimen voi rekisteröidä. Kysymme rekistereiltä vain nimestä emmekä koskaan kerro, kuka haluaa tietää | Sopimus |
| **API-avaimet ja webhookit,** jos käytät niitä: mitä avaimella saa tehdä, milloin ja mistä internetosoitteesta sitä on käytetty ja mitä olemme lähettäneet webhookeillesi | Jotta omat ohjelmasi voivat toimia tililläsi ja näet, jos jokin on mennyt vikaan | Sopimus |
| **Tilaukset ja maksut:** mitä tilasit, laskut, ALV-tunniste, tilin saldo, maksuviitteet ja maksajan nimi tilisiirrossa | Tilauksen toimittamiseen ja kirjanpitoon | Sopimus sekä kirjanpito- ja verolainsäädäntö |
| **Tilausten tarkistus:** petoksen merkit tilauksessa (katso [alta](#decisions)) | Petosten estämiseen, sillä ne maksavat asiakkaillemme ja meille | Oikeutettu etumme estää petoksia |
| **Kutsut,** jos tulet asiakkaan linkin kautta tai jaat omasi: mikä tili avattiin kenenkin linkistä ja mitä siitä seurasi | Jotta molemmat saavat hyvityksensä ja näemme, jos joku kutsuu itsensä (katso [alta](#decisions)) | Sopimus ja oikeutettu etumme estää petoksia |
| **Viestit:** tukipyynnöt, ilmoitukset väärinkäytöstä ja pyynnöt saada rekisteröintitietoja | Vastaamiseen ja asian hoitamiseen | Sopimus, oikeutettu etumme vastata ja verkkotunnusvälittäjän lakisääteiset velvollisuudet |
| **Turvallisuusloki:** kirjautumiset ja muutokset, kuka ne teki ja mistä internetosoitteesta | Tilien ja verkkotunnusten suojaamiseen ja väärinkäytösten selvittämiseen | Oikeutettu etumme huolehtia turvallisuudesta |
| **Verkkosivuston loki:** mitä sivuja pyydettiin, milloin ja mistä internetosoitteesta ja millä selaimella. Siinä ei ole sitä, mitä haet, ellei sivun avaaminen epäonnistu | Vikojen löytämiseen ja hyökkäysten torjumiseen | Oikeutettu etumme huolehtia turvallisuudesta |
| **Tieto sähköposteista:** kenelle, aihe, milloin ja tuliko viesti perille, ei koskaan tekstiä | Jotta voimme osoittaa, että sääntöjen vaatimat muistutukset ja ilmoitukset lähetettiin | Verkkotunnusvälittäjän lakisääteiset velvollisuudet ja oikeutettu etumme näyttää asia toteen |
| **Evästeet** | Vain se, mitä sivusto tarvitsee toimiakseen: katso [Evästeet](route:legal.cookies) | Välttämätön pyytämääsi palvelua varten |

Suurin osa tiedoista tulee sinulta. Haltijan tiedot voi antaa myös asiakas, joka tilaa verkkotunnuksen hänelle tai antaa hänen verkkotunnuksensa toiselle tilille, ja maksutietoja saamme PayPalilta, maksupalvelimeltamme tai pankiltamme.

Pakollisiksi merkityt tiedot tarvitaan sopimusta varten tai rekisterin sääntöjen vuoksi. Ilman niitä emme voi rekisteröidä verkkotunnusta.

Emme myy tietoja, lähetä mainoksia, käytä kävijäseurantaa emmekä seuraa sinua muilla sivustoilla. :visitors_note

:mail_note

## Päätöksen tekee ihminen, ei ohjelma {#decisions}

Ohjelma etsii jokaisesta tilauksesta petoksen merkkejä: kertakäyttöinen sähköpostiosoite, suuri ensimmäinen tilaus, monta tilausta tai maksamatonta tilausta lyhyessä ajassa, tilaus muusta maasta kuin haltijan, tunnettua tavaramerkkiä muistuttava nimi, haltijan tiedot, jotka ovat käytössä myös muilla tileillä, tai alennuskoodi, jota sama haltija tai internetosoite on käyttänyt toisella tilillä. Maa päätellään omalla palvelimellamme, eikä sinusta kysytä keneltäkään muulta.

Ohjelma ei voi hylätä tilausta. Jos merkkejä on tarpeeksi, ihminen katsoo tilauksen ennen rekisteröintiä ja päättää asiasta.

Yhden asian ohjelma päättää itse: kutsua ei lasketa, jos molemmilla tileillä on sama jäsen, sähköpostiosoite, puhelinnumero tai yritys. Jos vain internetosoite on sama, ihminen katsoo asian. Jos mielestäsi erehdyimme, [kirjoita meille](route:support.create), niin ihminen katsoo asian uudelleen.

## Kuka muu saa tietosi {#recipients}

| Kuka | Mitä | Missä |
|---|---|---|
| **Traficom,** .fi-tunnuksissa | Haltijan tiedot ja henkilötunnus tai syntymäaika | Suomi |
| **Ahvenanmaan maakunnan hallitus,** .ax-tunnuksissa | Haltijan tiedot | Ahvenanmaa, Suomi |
| **OVHcloud,** .ovh-tunnuksissa | Haltijan tiedot ilman henkilötunnusta tai syntymäaikaa | Ranska |
| **Dynadot Inc,** kaikissa muissa päätteissä, ja sen kautta päätteen rekisteri, tietojen varmuustallentaja ja ICANN | Haltijan tiedot ilman henkilötunnusta tai syntymäaikaa | Yhdysvallat ja rekisterin maa |
| **PayPal (Europe) S.à r.l. et Cie, S.C.A.,** jos maksat sillä | Summa ja tilausnumero. Maksutietosi annat PayPalille itse | Luxemburg |
| **Pankkimme,** jos maksat tilisiirrolla | Tilisiirtosi tiedot | EU |
| **Yritys, joka toimittaa sähköpostimme** | Sähköpostiosoitteesi ja viestit | EU |
| **Yritys, jonka palvelimia vuokraamme** | Kaikki on palvelimilla, joita vain me ylläpidämme | EU |
| **Varmuuskopioiden säilytys** | Salatut kopiot kaikesta. Avain on vain meillä | EU |

Bitcoin-maksut otamme vastaan omalla maksupalvelimellamme, joten mikään maksuyhtiö ei saa tietojasi.

Yritykset, jotka tarjoavat palvelimemme, säilyttävät varmuuskopiomme ja toimittavat sähköpostimme, käsittelevät tietoja puolestamme eivätkä saa käyttää niitä muuhun.

Kun joku antaa verkkotunnuksen toiselle asiakkaallemme, tämä näkee antajan nimen sekä haltijan nimen, osoitteen, sähköpostiosoitteen ja puhelinnumeron mutta ei koskaan henkilötunnusta tai syntymäaikaa. Antaja näkee sähköpostiosoitteen, johon verkkotunnusta tarjottiin. Haltijalle, joka ei kuulu kumpaankaan tiliin, kerromme siitä sähköpostitse.

Jos otat käyttöön webhookin, kerromme nimeämällesi palvelimelle, mitä tililläsi tapahtuu. Sinä valitset, mistä se saa tiedon, ja vastaat siitä, mitä tiedoille siellä tapahtuu.

Kun käytät [WHOIS-hakuamme](route:tools.whois), useimpien päätteiden rekisteriltä kysyy oma selaimesi. Rekisteri näkee silloin internetosoitteesi ja sen, mitä verkkotunnusta haet. Päätteistä .fi, .ax ja muutamista muista kysyy palvelimemme, eikä rekisteri saa tietää, kuka haluaa tietää. Myös muut työkalumme kysyvät palvelimeltamme käsin. Emme pidä luetteloa siitä, mitä haetaan.

Päätteestä riippuu, mitä julkiset tiedot (WHOIS) kertovat haltijasta. Päätteiden .fi ja .ax rekisterit eivät julkaise yksityishenkilöstä mitään. Organisaatiosta ne julkaisevat nimen, Y-tunnuksen ja osoitteen, .ax myös sähköpostiosoitteen ja puhelinnumeron.

Useimmissa Dynadotin kautta rekisteröitävissä päätteissä päätät itse. Kun WHOIS-suojaus on päällä, kuten se henkilöllä alusta alkaen on, tiedot eivät kerro haltijasta mitään. Kun se on pois päältä, kuka tahansa voi katsoa haltijan nimen, osoitteen, sähköpostiosoitteen ja puhelinnumeron, joten henkilön tiedot tehdään julkisiksi vain, jos hän suostuu siihen. Hän voi perua suostumuksensa milloin tahansa verkkotunnuksen sivulla tai kirjoittamalla meille. Jotkin päätteet eivät salli WHOIS-suojausta: ne luetellaan [verkkotunnusten säännöissä](route:domain-rules#privacy).

Rekisteröintitietoja annamme viranomaisille ja muille, joilla on siihen laillinen syy, [verkkotunnusten sääntöjen](route:domain-rules#requests) mukaisesti, sekä tuomioistuimille ja viranomaisille, kun laki vaatii sitä.

## EU:n ulkopuolelle siirtyvät tiedot {#transfers}

Palvelimemme ja varmuuskopiomme ovat EU:ssa. Tietoja siirtyy sen ulkopuolelle näissä tapauksissa:

- Jos rekisteröit Dynadotin kautta myytävän päätteen, haltijan tiedot siirtyvät Dynadotille Yhdysvaltoihin ja päätteen rekisteriin, joka voi olla missä maassa tahansa. Tilaamaasi rekisteröintiä ei voi tehdä ilman tätä (GDPR:n 49 artiklan 1 kohdan b alakohta).
- PayPal ja sähköpostimme toimittava yritys voivat siirtää tietoja EU:n ulkopuolelle oman konserninsa sisällä. Ne tekevät sen EU:n ja Yhdysvaltojen tietosuojakehyksen tai Euroopan komission vakiolausekkeiden nojalla.

## Kauanko säilytämme tietosi {#retention}

[[retention]]

## Miten suojaamme tiedot {#security}

- Kaikki yhteydet sivuillemme on salattu. Salasanat tallennetaan vain tiivisteinä ja henkilötunnukset ja siirtokoodit salattuina.
- Tietoihin pääsee vain oma henkilökuntamme, ja siihen tarvitaan kaksivaiheinen tunnistautuminen. Lokista näkyy, kuka teki mitä.
- Yhteys Traficomiin kulkee omalta palvelimeltaan.
- Varmuuskopiot salataan ennen kuin ne lähtevät palvelimeltamme.
- Jos tietosi joutuvat vakavaan vaaraan, kerromme siitä viipymättä sinulle ja tietosuojavaltuutetulle.

## Oikeutesi {#rights}

- **Näe ja lataa tiedot.** Tililläsi on sivu [Tietosi](route:account.privacy), jolta lataat kaiken yhtenä tiedostona.
- **Korjaa ne.** Useimmat tiedot voit korjata tililläsi. Muista kerro meille.
- **Pyydä poistamaan ne.** [Sulje tilisi](route:account.privacy), niin poistamme tietosi, kun sulkemisesta on kulunut :closed_account_time. Se, minkä laki velvoittaa meidät säilyttämään, säilyy yllä olevan taulukon ajan.
- **Vastusta tai rajoita.** Voit vastustaa käyttöä, joka perustuu oikeutettuun etuumme, ja pyytää meitä rajoittamaan tietojesi käyttöä siksi aikaa, kun jotain selvitetään.
- **Ota tiedot mukaasi.** Lataamasi tiedosto on muodossa, jota muutkin ohjelmat osaavat lukea.

Jos olet verkkotunnuksen haltija mutta et asiakkaamme, sinulla on samat oikeudet: kirjoita meille [tukilomakkeella](route:support.create).

Vastaamme kuukauden kuluessa ja maksutta. Varmistamme ensin, että kysyjä olet sinä.

Jos käsittelemme tietojasi mielestäsi väärin, voit valittaa tietosuojavaltuutetulle ([tietosuoja.fi](https://www.tietosuoja.fi/)) tai sen EU-maan tietosuojaviranomaiselle, jossa asut.

## Muutokset tähän selosteeseen {#changes}

Päivitämme tätä selostetta, kun toimintamme muuttuu. Sivun alussa oleva päivämäärä kertoo version. Jos muutos on sinulle merkittävä, kerromme siitä sähköpostitse.
