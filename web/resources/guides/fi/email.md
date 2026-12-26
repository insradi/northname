---
title: Näin otat sähköpostin käyttöön verkkotunnuksessasi
summary: Oma osoite vaatii kolme asiaa: paikan, johon posti tulee, oikeat tietueet nimipalvelussa ja tarkistuksen, että kaikki on kunnossa.
---

## Päätä, minne posti tulee {#where}

Pelkässä verkkotunnuksessa ei ole postilaatikoita. Näin niitä tavallisesti hankitaan:

- **Sähköpostipalvelu,** kuten Google Workspace tai Microsoft 365. Maksat palvelulle jokaisesta postilaatikosta, ja luet ja kirjoitat omalla osoitteellasi.
- **Verkkosivujesi ylläpitäjä.** Monella niistä postilaatikot kuuluvat samaan hintaan.
- :forwarding_choice
- **Ei sähköpostia lainkaan.** Kerro se silloin nimipalvelussa. Muuten muut voivat kirjoittaa verkkotunnuksen nimissä, eikä kukaan huomaa eroa.

## Lisää tietueet nimipalveluun {#records}

| Tietue | Mitä se kertoo |
|---|---|
| **MX** | Mitkä palvelimet ottavat verkkotunnuksen sähköpostin vastaan |
| **SPF** | Mitkä palvelimet saavat lähettää sähköpostia sen nimissä |
| **DKIM** | Avaimen, jolla viestien allekirjoitus tarkistetaan |
| **DMARC** | Mitä tehdään viestille, joka ei läpäise tarkistuksia, ja minne raportit lähetetään |

Jos verkkotunnus on nimipalvelimillamme, avaa sen DNS-sivu tililläsi ja valitse palvelusi. Lisäämme kaikki sen tarvitsemat tietueet, näytämme ensin, mikä muuttuu, ja voit perua muutoksen. Nämä palvelut tunnemme:

[[mail-services]]

Muita palveluja varten lisää niiden antamat tietueet yksitellen. Jos verkkotunnus on jonkun muun nimipalvelimilla, tietueet lisätään siellä.

:forwarding_steps

## SPF: tavalliset virheet {#spf}

- **Kaksi tietuetta.** Niitä saa olla vain yksi, ja kahdesta kumpaakaan ei oteta huomioon. Jos käytät kahta palvelua, laita molemmat samaan tietueeseen: `v=spf1 include:_spf.google.com include:sendgrid.net ~all`.
- **Liian monta palvelua.** Tietueen lukeminen saa vaatia enintään kymmenen DNS-hakua, ja jokainen palvelu vie niistä yhden tai useamman. Poista ne, joita et enää käytä.
- **Avoin loppu.** Tietueen lopussa pitää olla `~all` tai `-all`. Jos siinä on `+all`, kuka tahansa saa lähettää nimissäsi.

## DMARC: askel kerrallaan {#dmarc}

1. Aloita pelkällä seurannalla: `v=DMARC1; p=none; rua=mailto:reports@example.com`. Saat raportteja siitä, ketkä lähettävät nimissäsi, eikä mitään hylätä.
2. Lue niitä muutaman viikon ajan. Jos jokin oma palvelusi ei läpäise tarkistuksia, korjaa sen SPF tai DKIM.
3. Vaihda `none` arvoon `quarantine`, niin väärennökset menevät roskapostiin.
4. Kun kaikki on kunnossa, vaihda arvoksi `reject`, niin ne hylätään.

## Tarkista {#check}

- [SPF- ja DMARC-tarkistus](route:tools.email) lukee tietueet ja kertoo, mitä puuttuu tai mikä on väärin.
- Lähetä viesti johonkin muuhun postilaatikkoon ja katso sen tietoja. Gmailissa valitse ”Näytä alkuperäinen”: SPF:n, DKIM:n ja DMARCin kohdalla pitää lukea PASS.
- Muutitko jotakin etkä näe eroa? Muut saattavat vielä muistaa vanhan tietueen, yleensä tunnin tai kaksi ja enintään muutaman päivän.
