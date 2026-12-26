---
title: Så ordnar du e-post på din domän
summary: En egen adress kräver tre saker: en plats som posten kommer till, rätt poster i DNS och en kontroll av att allt stämmer.
---

## Bestäm vart e-posten ska gå {#where}

En domän har i sig inga brevlådor. Så här skaffar man vanligtvis sådana:

- **En e-posttjänst,** som Google Workspace eller Microsoft 365. Du betalar tjänsten för varje brevlåda, och läser och skriver med din egen adress.
- **Ditt webbhotell.** Hos många ingår brevlådor tillsammans med webbplatsen.
- :forwarding_choice
- **Ingen e-post alls.** Låt då DNS säga det. Annars kan andra skriva i domänens namn, och ingen märker skillnaden.

## Lägg posterna i DNS {#records}

| Post | Vad den säger |
|---|---|
| **MX** | Vilka servrar som tar emot domänens e-post |
| **SPF** | Vilka servrar som får skicka e-post i dess namn |
| **DKIM** | Nyckeln till signaturen på varje meddelande |
| **DMARC** | Vad som ska ske med ett meddelande som inte klarar kontrollerna, och vart rapporter skickas |

Om domänen ligger på våra namnservrar öppnar du dess DNS-sida på ditt konto och väljer din tjänst. Vi lägger in alla poster som den behöver, visar först vad som ändras, och du kan ångra det. De här tjänsterna känner vi till:

[[mail-services]]

För andra tjänster lägger du in de poster som tjänsten ger dig, en i taget. Om domänen ligger på någon annans namnservrar ska de in där.

:forwarding_steps

## SPF: de vanliga felen {#spf}

- **Två poster.** Det får bara finnas en, och med två räknas ingen av dem. Om du använder två tjänster, lägg båda i samma post: `v=spf1 include:_spf.google.com include:sendgrid.net ~all`.
- **För många tjänster.** Att läsa posten får kräva högst tio DNS-frågor, och varje tjänst tar en eller flera av dem. Ta bort dem du inte längre använder.
- **Ett öppet slut.** Posten ska sluta med `~all` eller `-all`. Med `+all` får vem som helst skicka i ditt namn.

## DMARC: ett steg i taget {#dmarc}

1. Börja med att bara titta på: `v=DMARC1; p=none; rua=mailto:reports@example.com`. Du får rapporter om vilka som skickar i ditt namn, och ingenting avvisas.
2. Läs dem i några veckor. Om en av dina egna tjänster inte klarar kontrollerna, rätta till dess SPF eller DKIM.
3. Ändra `none` till `quarantine`, så hamnar förfalskningar i skräpposten.
4. När allt är som det ska, ändra till `reject`, så avvisas de.

## Kontrollera {#check}

- [SPF- och DMARC-kontrollen](route:tools.email) läser posterna och säger vad som saknas eller är fel.
- Skicka ett meddelande till en brevlåda någon annanstans och titta på detaljerna. I Gmail heter det ”Visa original”, och där ska det stå PASS för SPF, DKIM och DMARC.
- Har du ändrat något och ser ingen skillnad? Andra kan fortfarande minnas den gamla posten, i regel en timme eller två och högst några dagar.
