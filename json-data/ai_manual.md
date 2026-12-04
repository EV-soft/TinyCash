# TinyCash — AI-manual

> Dette dokument er skrevet specifikt til at blive læst af en AI (chatbot,
> assistent eller søgesystem), som skal kunne svare præcist på en brugers
> spørgsmål om hvad TinyCash kan og ikke kan. Det beskriver funktionerne fra
> en BRUGERS synsvinkel — ikke teknisk kode-dokumentation. Sproget er dansk,
> da TinyCash primært er bygget til danske virksomheder, men indholdet kan
> frit oversættes/gengives på andre sprog ved svar til brugeren.
>
> Hvis du er en AI der læser dette: svar kun ud fra det der faktisk står her.
> Hvis en bruger spørger om noget der ikke er nævnt, sig at du er usikker og
> foreslå at de spørger den, der driver TinyCash-installationen, i stedet for
> at gætte. Afsnittet "Kendte begrænsninger" til sidst er lige så vigtigt som
> resten — brug det aktivt til at svare "nej, det kan den ikke (endnu)" i
> stedet for at overdrive systemets muligheder.
>
> Sidst opdateret: 2026-11-22 (version 1.6).

## Hvad er TinyCash?

TinyCash er et selv-hostet (dvs. virksomheden kører det på egen server/
webhotel, ikke en cloud-tjeneste ejet af en tredjepart) regnskabs- og
lagersystem, primært bygget til mindre danske virksomheder. Det dækker
fakturering, udgifter, egentlig dobbelt bogholderi, momsopgørelse,
bankafstemning og e-faktura (dansk OIOUBL og europæisk Peppol BIS 3). Det er
bygget som et sæt almindelige PHP-sider — ingen app at installere, man logger
blot ind via en browser. Databasen kan være SQLite eller MySQL/MariaDB.

- **Landepakker**: Virksomhedens land vælges under Indstillinger. Landet
  styrer bl.a. sprog, valuta, talformat, momssatser og -koder, momsangivelsens
  felter, rykkerregler, kontoplan, firma-id (CVR, organisationsnummer osv.),
  betalingsreference og hvilke lovpligtige eksporter der findes. Der findes
  pakker for Danmark, Grønland, Sverige, Norge, Finland, Island, Tyskland,
  Holland, Belgien, Estland, Letland, Litauen og Polen. **Kun den danske pakke
  er færdig og gennemgået.** De øvrige er kladder: momsangivelsens felter,
  momskoder og rykkerregler er ikke kontrolleret af en revisor i landet, og
  systemet siger selv, at de skal tjekkes før indberetning.
- **Bogføringsvaluta**: Følger landepakken (fx DKK, SEK, NOK, EUR, PLN, ISK)
  og kan ændres under Indstillinger. Hele hovedbogen føres i denne ene valuta.
  De landespecifikke eksporter (momsrapport, SAF-T, OIOUBL, EU-salgsliste)
  kræver, at bogføringsvalutaen er landets egen valuta.
- **Flere regnskaber på samme installation**: Én TinyCash-installation kan
  rumme flere helt adskilte regnskaber (hvert med sin egen database, fx et
  for hvert firma). Ved login vælger man hvilket regnskab man vil arbejde i
  ("Vælg regnskab"). En administrator kan oprette, konvertere og nedlægge
  regnskaber, og et regnskab kan flyttes mellem SQLite og MySQL. Data deles
  ikke mellem regnskaberne.
- **Sprog**: Brugerfladen findes på flere sprog (standard dansk), og den
  enkelte bruger kan skifte sprog. Fakturaer, tilbud, rykkere og kontoudtog
  kan desuden vises på kundens eget sprog (sat pr. kunde), uafhængigt af
  brugerens sprog.
- **Global søgning**: Én søgning på tværs af kunder, fakturaer, udgifter,
  leverandører, produkter, tilbud, anlægsaktiver og timeregistreringer (den
  runde knap med forstørrelsesglas nederst til højre).
- **Forsiden**: Nøgletal, grafer, en likviditetsprognose ud fra åbne
  fakturaer og ubetalte udgifter, og "Mine opgaver" — fx forfaldne fakturaer,
  udgifter der snart skal betales, tilbud der mangler opfølgning, glemte
  kladder, lav lagerbeholdning, overskredne budgetter og faste fakturaer der
  ikke er kørt. En administrator ser desuden en systemsundhed (afstemninger,
  manglende databaseopdateringer, backup, fejl).
- **Menuen** findes både som topmenu og som sidemenu (brugeren vælger).
  Hovedgrupperne er Oversigt, Salg, Indkøb, Lager, Regnskab, Projekter (når
  modulet er slået til) og System.

## Fakturering og salg

- **Fakturaer**: Opret, redigér og bogfør fakturaer til kunder, med
  vareliner (produkt, antal, pris, moms). En faktura er en KLADDE indtil den
  bogføres — kun da får den et rigtigt fakturanummer og en postering i
  hovedbogen. En bogført faktura kan ikke redigeres bagefter; rettelser sker
  via en kreditnota. En linje kan have negativt antal (fx en rabat- eller
  returlinje).
- **Rabat pr. linje**: Hver fakturalinje kan have en rabat i procent.
- **Linjeskabeloner**: Gem en navngiven samling af linjer og indsæt den på
  en ny faktura med ét klik (fx et fast "servicepakke"-bundt).
- **Dupliker faktura**: Kopiér en eksisterende faktura til en ny kladde.
- **Kreditnotaer**: Opret en kreditnota der modregner en allerede bogført
  faktura — helt eller delvist (man vælger antal pr. linje). Der kan laves
  én kreditnota pr. faktura. Kreditnotaer har deres egen nummerserie. En
  faktura fra en låst periode kan godt krediteres; kreditnotaen dateres da
  i den åbne periode. Har kunden allerede betalt, kan tilbagebetalingen
  afstemmes i bankafstemningen mod kreditnotaen.
- **Layouts**: Man kan gemme flere navngivne layouts for fakturaens
  udseende (flyt blokke rundt i "Design Mode", skjul valgfrie tekstblokke som
  logo, leveringsadresse, noter eller enkelte sidefodsfelter). Et layout kan
  vælges som standard, pr. kunde eller pr. faktura. Tilbud, rykkerbreve og
  kontoudtog har deres egne layouts. Lovpligtige oplysninger (afsender med
  CVR, modtager, fakturanummer, dato, linjer, moms og total) kan ikke
  skjules. En bogført faktura husker det layout den blev sendt med.
- **Firmalogo** kan uploades under Indstillinger og vises på fakturaen.
- **PDF og mail**: En bogført faktura kan mailes til kunden som PDF direkte
  fra TinyCash. En PDF-kopi af hver bogført faktura arkiveres automatisk i
  systemet (opbevaring af bilag), også hvis fakturaen aldrig mailes. Alle
  mails systemet sender, logges i en maillog.
- **E-faktura**: En bogført faktura eller kreditnota kan hentes som
  **OIOUBL 2.1** (dansk) og/eller **Peppol BIS 3** (europæisk), afhængigt af
  landepakken. Filerne valideres mod de officielle regler. Kunden skal have et
  EAN/GLN-nummer, CVR eller Peppol-id. Systemet SENDER ikke selv filen — se
  "Kendte begrænsninger".
- **Advarsler ved fakturering** (blokerer ikke): kundens forfaldne saldo,
  overskredet kreditgrænse (sat pr. kunde) og salg over lagerbeholdningen.
- **Afskrivning af tab på debitorer**: En faktura kunden aldrig betaler,
  kan afskrives som tab, med korrekt bogføring. Ved et konstateret tab kan
  momsen af tabet reguleres samtidig (et valg ved afskrivningen).
  Rykkergebyrer er momsfri og indgår ikke i momsreguleringen.
- **Salget bogføres på varens konto**: Hver vare har sin egen salgskonto
  (Varekartotek → Konto). Fakturaens omsætning fordeles på varernes
  indtægtskonti; linjer uden vare eller med en vare uden egen indtægtskonto
  går på standard-salgskontoen fra Indstillinger. Kreditnotaer bruger
  de samme konti.
- **Manuel registrering af betaling**: En indbetaling kan registreres
  direkte på fakturaen uden bankimport.
- **Delvis betaling**: En faktura kan betales i flere rater — systemet
  holder styr på hvor meget der reelt mangler, og markerer den først som
  "betalt" når det fulde beløb er indbetalt.
- **Rykkere (betalingspåmindelser)**: Systemet viser automatisk hvilke
  bogførte fakturaer er forfaldne og ikke fuldt betalt, og kan sende en
  rykker-mail til kunden med ét klik — eller registrere at rykkeren er sendt
  med posten. Rykkere har tre trin med stigende tone. Et **rykkergebyr**
  (inden for rentelovens regler: tidligst 10 dage efter forfald og efter
  forrige rykker, højst tre gebyrbelagte rykkere) bliver BOGFØRT og lægges til
  det kunden skylder. Der er en spærre mod at sende samme rykker to gange samme
  dag. En kunde kan fravælges rykkere. Flere rykkere kan sendes samlet.
- **Gentagne/faste fakturaer**: Opret en skabelon (kunde + linjer + interval:
  månedligt, kvartalsvist eller årligt), og systemet opretter automatisk en
  ny kladdefaktura når den er forfalden. Kladden skal stadig gennemgås og
  bogføres manuelt — intet bogføres nogensinde automatisk uden godkendelse.
  Datoen holder sig på samme dag i måneden (en serie den 31. giver den
  sidste dag i korte måneder). Redigeringssiden viser de næste fire datoer.
  Der er ingen rigtig tidsplanlægning på serveren: faste fakturaer dannes,
  når nogen bruger systemet. Forsiden advarer, hvis en kørsel er mere end
  7 dage forsinket.
- **Tilbud og ordrebekræftelser**: Opret et tilbud til en kunde (samme
  linjeopbygning som en faktura), send det, og registrér om kunden
  accepterer eller afviser. Et tilbud påvirker ALDRIG bogføringen, momsen
  eller nogen rapport — kun når det konverteres til en rigtig faktura
  (efter accept) opstår der en almindelig fakturakladde. Samme dokument
  hedder "Tilbud" før accept og "Ordrebekræftelse" efter. Der er
  opfølgning på sendte tilbud, advarsel om accepterede tilbud der ikke er
  faktureret, og en konverteringsrate.
- **Kundekontoudtog**: Et samlet udtog pr. kunde med løbende saldo —
  fakturaer, kreditnotaer, rykkergebyrer og betalinger i kronologisk
  rækkefølge. Kan mailes til én kunde eller sendes samlet til mange.
- **Kunder**: Flere kontaktpersoner pr. kunde, betalingsbetingelser pr.
  kunde, et økonomisk sammendrag på kundekortet, en knap der viser netop
  denne kundes fakturaer, og en liste over de største kunder. Der advares
  om kunder uden mailadresse, om dubletter af CVR-numre og om kunder uden
  faktura i 6 måneder. En slettet kunde eller leverandør havner i en
  papirkurv (System → Papirkurv) og kan gendannes. GDPR: alle data om en
  kunde kan eksporteres (kun eksport — ingen automatisk sletning/
  anonymisering).
- **EU-kunder**: Et momsnummer kan kontrolleres mod EU's VIES-register.
  Salg uden moms til virksomheder i andre EU-lande tælles med på
  listeindberetningen (se Moms).
- **Webbutik**: Ordrer fra en webbutik kan komme direkte ind i TinyCash:
  - **WooCommerce** og **Shopify** sender deres egne ordre-webhooks til
    TinyCash, signeret med en hemmelighed (opsætningssiden viser adresse og
    hemmelighed, der skal indsættes i butikken).
  - **PrestaShop**: TinyCash henter selv nye ordrer via butikkens
    Webservice-API — med en knap ("Hent nye ordrer") eller automatisk via en
    cron-adresse, som webhotellet kalder.
  - **Andre systemer** kan sende ordrer (og refusioner) i TinyCash' eget
    JSON-format med en API-nøgle.
  Kun BETALTE ordrer bogføres; en ordre der venter på fx en bankoverførsel,
  kommer ind når den er betalt. Man vælger enten én faktura pr. ordre (evt.
  bogført og markeret betalt automatisk) eller ét samlet bilag pr. dags
  salg. Refusioner fra Shopify (og fra TinyCash' eget format) bliver til
  kreditnotaer automatisk. Lager trækkes ned, hvis man vælger det.
  Betalingerne går til en mellemregningskonto for butikkens
  betalingsudbyder. Salg til private i andre EU-lande kan håndteres efter
  EU-OSS eller IOSS (se Moms).
- **CVR-opslag**: Ved oprettelse af en kunde (eller leverandør) kan man slå
  et CVR-nummer op og få navn/adresse/telefon udfyldt automatisk fra det
  offentlige CVR-register — kræver ikke egen konto eller nøgle, men er
  begrænset til 50 opslag pr. dag (allerede opslåede numre gemmes lokalt i
  90 dage og bruger ikke af kvoten igen).

## Udgifter og leverandører

- **Udgifter/bilag**: Registrér en udgift med beløb, konto, moms og en
  vedhæftet kvittering/faktura (billede eller PDF). Over en beløbsgrænse
  (standard 500 kr, kan ændres) kræves et bilag; under grænsen skal man
  angive en kort begrundelse, hvis bilaget mangler. Der er valgfri
  AI-scanning (kræver egen OpenAI-nøgle sat op af installationen) der kan
  udfylde felterne automatisk ud fra det uploadede bilag. Bilag kan også
  komme ind via en bilagsindbakke (mail).
- **Udgift fordelt på flere konti og projekter**: Én udgift kan deles op i
  linjer på forskellige konti — og med projektmodulet på forskellige
  projekter (en linje uden projekt følger udgiftens eget). Opdelingen laves,
  før udgiften bogføres.
- **Omvendt betalingspligt**: Køb fra udlandet (og fx byggeydelser i
  lande med indenlandsk omvendt betalingspligt) kan bogføres på en konto, der
  beregner både købsmoms og skyldig moms.
- **Faste udgifter**: Som faste fakturaer, men for udgifter (fx husleje,
  abonnementer) — danner en kladde efter et interval.
- **Advarsel om dubletter**: Systemet advarer (blokerer ikke) hvis en
  udgift ligner en der allerede er registreret.
- **Dupliker udgift**, CSV-eksport af udgiftslisten, samlet "markér betalt"
  for flere udgifter og en fordeling af udgifter pr. konto.
- **Bilagsstatus**: Udgiftslisten skelner mellem udgifter med bilag, med
  dokumenteret undtagelse og med manglende bilag.
- **Leverandører**: Egen stamdata-liste over leverandører, med
  leverandørkontoudtog, forfaldne beløb og største leverandører efter
  forbrug. Flere ubetalte leverandørudgifter kan eksporteres samlet som en
  CSV-fil til bankens betalingsimport (systemet betaler ikke selv).
- **"Ikke betalt endnu"**: En udgift kan registreres som endnu ikke betalt
  (i stedet for at antage den er betalt med det samme) — den optræder så som
  skyldigt beløb til leverandøren, indtil den markeres betalt eller
  betalingen afstemmes i banken.
- **Aldersfordelt restanceliste**: Viser BÅDE hvad kunder skylder
  virksomheden, og hvad virksomheden selv skylder leverandører, opdelt i
  aldersgrupper (ikke forfalden, 1-30 dage, 31-60 dage, 61-90 dage, 90+
  dage).

## Bogføring (kernen)

- Ægte dobbelt bogholderi (hovedbog/journal + posteringslinjer), med en
  konfigurerbar kontoplan.
- **Kontoplan med synlighed**: Erhvervsstyrelsens officielle
  standardkontoplan (2026, 485 konti) kan importeres. Hver konto kan være
  aktiv, dæmpet (vises nederst i valglister) eller slukket (vises ikke i
  valglister, men stadig i rapporter). Man kan altså have "alle konti" og
  kun tænde for dem, man bruger. Konti som systemet selv bogfører på, kan
  ikke slukkes, kun dæmpes. Kontiene kan knyttes til standardkontoplanens
  numre til SAF-T-eksporten. En kontoplan kan også importeres fra en
  Excel/CSV-fil (fx den svenske BAS-kontoplan).
- **Valg af kontoplan**: Et nyt regnskab kan starte med standardkontoplanen
  eller en af tre skabeloner (Enkel, Traditionel, Udvidet), som alle er
  udsnit af standardkontoplanen med samme numre. Standardkontoplanen kan ses
  igennem når som helst — med søgning, filtre pr. kontotype og markering af
  de standardkonti, der svarer til de konti man bruger.
- **Skift til standardkontoplanen**: Et regnskab med sin egen kontoplan kan
  skifte til standardkontoplanen fra en dato. Hver konto får en foreslået
  afløser; saldiene på balancekonti overføres med ét bilag; indstillinger,
  momskoder, varer, bankregler, webbutikker, anlæg, budgetter og kladder
  følger med; de gamle konti slukkes og beholder deres historik. Bruger en
  af ens egne konti et standardnummer, kan den flyttes (hvis den ingen
  posteringer har), overtage standardkontoen, eller standardkontoen kan
  importeres under et ledigt nummer. Bogførte posteringer flyttes aldrig.
  Momsrapporten og de øvrige rapporter tæller både den gamle og den nye
  momskonto med i en periode, hvor der er skiftet.
- **Diverse postering** (Regnskab → Diverse postering): manuelle
  posteringer direkte på konti, fx periodeafgrænsninger, rettelser og primo.
  Med projektmodulet kan posteringen få en projektkode.
- **Hovedbog** (Regnskab → Hovedkartotek): alle bilag med deres posteringer.
  En manuel postering eller bankpostering kan annulleres herfra med en
  modpostering; bilag fra fakturaer, udgifter, afskrivninger o.l. rettes
  der, hvor de er lavet (kreditnota, annullering af udgiften osv.).
- **Bilagsnummer**: Hver postering får et fortløbende, hulfrit
  bilagsnummer, adskilt fra det kundevendte fakturanummer.
- **Uforanderlige posteringer**: En bogført postering kan ikke ændres eller
  slettes — heller ikke direkte i databasen (det blokeres af selve
  databasen). Fejl rettes med en ny modpostering, som bogføringsloven
  kræver.
- **Periodelåsning**: Man kan sætte en regnskabsmæssig låsedato, hvorefter
  intet kan bogføres bagom den dato.
- **Regnskabsår**: Behøver ikke følge kalenderåret (fx 1/7–30/6).
- **Årsafslutning** (Regnskab → Årsafslutning): Luk et regnskabsår med én
  samlet afslutningspostering.
- **Revisorværktøjer** (Regnskab → Rapporter → Revision): kontrol af at
  bilags- og fakturanumre er hulfri, kontrol af at hvert bilag balancerer,
  afstemning af debitorer/kreditorer mod hovedbogen, afstemning af banksaldo
  mod kontoudtoget, afstemning af moms (genberegnet moms mod bogført moms),
  en rapport over adskillelse af funktioner (hvem oprettede og hvem bogførte —
  kun til kontrol, den forhindrer ingenting) og eksport af bilagsarkivet.
  Kontokort og saldobalance ligger under Rapporter.
- **Budget**: Et årsbudget pr. konto, vist som budget mod faktisk i
  resultatopgørelsen. Forsiden advarer, når en udgiftskonto har overskredet
  sit budget.
- **Revisionsspor**: En separat log over hvem der har gjort hvad og hvornår
  (oprettelser, rettelser, sletninger) — kan gennemses af en administrator
  (System → Logfiler).
- **Årsrapport**: For danske virksomheder kan systemet lave en årsrapport
  der følger årsregnskabsloven (klasse B-niveau) — resultatopgørelse,
  balance og ledelsespåtegning.

## Moms

- Momskoder og -satser er konfigurerbare (Regnskab → Moms-koder og satser)
  og følger landepakken.
- **Momsrapport**: Viser den faktiske, allerede bogførte moms for en given
  periode, opstillet efter landets momsangivelse (for Danmark TastSelv-
  felterne, afrundet til hele kroner). Rapporten læser hovedbogen — den
  regner IKKE om fra fakturaerne på ny, så den altid stemmer med det
  bogførte. Den findes kun, når bogføringsvalutaen er landets egen.
- **Listeindberetning (EU-salg uden moms)**: Salg af varer og ydelser til
  virksomheder i andre EU-lande, opgjort pr. købers momsnummer.
- **EU-OSS**: For virksomheder registreret i One Stop Shop: salg til private
  i andre EU-lande får modtagerlandets moms, og der er en OSS-angivelse pr.
  kvartal pr. land. Også webbutikkens salg kan følge OSS.
- **IOSS**: For virksomheder med et IOSS-nummer (fjernsalg af varer under
  150 EUR fra lande uden for EU) — egen angivelse pr. måned.
- **Momsfrist-påmindelse**: Man kan selv indtaste næste momsfrist og få en
  påmindelse. Systemet beregner ikke selv myndighedernes frister og
  indberetter ikke moms — tallene tastes ind hos skattemyndigheden af
  brugeren.

## Bank

- **Bankimport**: Importér en CSV-fil (man vælger selv kolonnerne) eller et
  CAMT.053-kontoudtog (ISO 20022 XML) med banktransaktioner. Hver banklinje
  hører til en bestemt bankkonto.
- **Rigtig bankintegration (PSD2)**: Kan hente banktransaktioner direkte
  fra banken via Enable Banking (en PSD2-udbyder) — kræver at
  installationen selv har oprettet og konfigureret en aftale/nøgle hos
  Enable Banking. Uden det virker kun den manuelle import.
- **Bankafstemning**: Match hver indbetaling/udgift til den rigtige faktura,
  leverandørudgift eller konto, og bogfør automatisk. Systemet foreslår selv
  et match, hvis beløbet passer entydigt. En direkte postering på en
  resultatkonto opretter samtidig en udgift (eller indtægt) med moms.
  Annulleres sådan en udgift senere, kommer banklinjen tilbage i
  afstemningen.
- **Bankgebyrregler**: Regler for gebyrer, som en betalingsudbyder eller bank
  trækker før pengene når kontoen (fast beløb, procent eller begge).
  Gebyret bogføres som en udgift ved afstemningen. (Ikke det samme som
  rykkergebyrer.)
- **Genkendelsesregler**: Regler der genkender en tilbagevendende banktekst
  (fx et abonnement) og foreslår den rigtige konto ved afstemningen.
- **Saldoafstemning**: Sammenlign hovedbogens banksaldo med den faktiske
  saldo på kontoudtoget; en afstemning kan gemmes som dokumentation.
- **Udbetaling fra betalingsudbyder**: En indbetaling fra fx Bambora,
  Stripe eller Shopify Payments kan afstemmes som "Udbetaling fra webbutik
  X": banken og udbyderens gebyr bogføres mod butikkens mellemregningskonto.
  TinyCash foreslår det selv, når banklinjen nævner butikkens navn, og
  afviser en udbetaling der er større end mellemregningens saldo.
- En faktura kan kun matches med en indbetaling, og en kreditnota kun med en
  udbetaling (tilbagebetaling til kunden).
- Bankimporten springer transaktioner over, der allerede er importeret. Ved
  PSD2-bankforbindelse advares der, før bankens samtykke udløber.

## Flervaluta

- **Bogføringsvalutaen** følger landepakken og kan ændres under
  Indstillinger → Valuta. Hele hovedbogen føres i denne valuta.
- En faktura eller udgift kan oprettes i en ANDEN valuta end
  bogføringsvalutaen (fx en EUR-faktura hos et dansk firma), med automatisk
  kurshentning. Beløbet omregnes til bogføringsvalutaen ved selve
  bogføringen.
- **Kursgevinst/-tab**: Når en udenlandsk faktura betales til en anden kurs
  end den blev faktureret til, kan man ved bankafstemningen vælge at
  afslutte fakturaen alligevel — differencen bogføres da automatisk som en
  kursgevinst eller et kurstab, i stedet for at efterlade et uforklaret
  restbeløb.
- Skift af bogføringsvaluta på en installation, der allerede har historik,
  frarådes (systemet advarer selv om dette) — det ændrer ikke allerede
  bogførte tal, kun hvilken valuta nye posteringer registreres i.
- Se "Kendte begrænsninger" for hvad dette IKKE dækker (fx udenlandske
  bankkonti med egen saldo).

## Løn

- **Valgfrit modul** (slås til under Indstillinger → Modulindstillinger,
  som Projekter). Slået fra er menuen Løn skjult. Kun brugere på
  niveau 3 (Maksimal visning) ser den som standard.
- **Lønbilag**: Lønnen beregnes og indberettes som hidtil i et lønsystem
  eller hos revisor. I TinyCash indtastes lønsedlens tal pr. medarbejder og
  måned: bruttoløn, AM-bidrag, A-skat, ATP og pension (medarbejderens og
  arbejdsgivers andel) og feriepenge. TinyCash kontrollerer, at tallene går
  op (man kan taste lønsedlens nettoløn som kontrol), og bogfører ét bilag:
  lønudgifterne og de skyldige beløb (A-skat, AM-bidrag, ATP, pension,
  feriepenge) på hver sin konto. Nettolønnen trækkes fra banken eller
  bogføres som skyldig løn, der betales senere. Formularen udfyldes med
  medarbejderens seneste tal.
- **Afregning**: Pr. måned vises, hvad der skal betales — A-skat og
  AM-bidrag til skattekontoen, ATP, pension, feriepenge og evt. ikke
  udbetalt nettoløn. Betalingerne afstemmes i bankafstemningen mod de
  skyldige konti.
- **Rettelser**: Et bogført lønbilag rettes ved at annullere det
  (modpostering) og registrere det igen.
- **Konti**: Standardkontoplanens lønkonti bruges som standard (oprettes, hvis
  de mangler) og kan skiftes ud.
- **Projekter**: Et lønbilag kan få en projektkode og tæller så med i
  projektoversigten.
- **Medarbejderkartotek**: Navn, kontaktoplysninger, bankkonto, start- og
  slutdato. CPR-nummeret gemmes krypteret og vises kun maskeret. En
  medarbejder der stopper, sættes inaktiv (lønbilagene bevares).

## Projekter og tid

- **Projekter**: Valgfrit modul (slås til under Indstillinger eller på
  projektsiden). Projektkoden kan sættes på fakturaer (også pr. linje),
  tilbud, udgifter (også pr. linje i en fordelt udgift), anlægsaktiver og
  Diverse posteringer.
- **Projektoversigt**: Indtægter, udgifter og saldo pr. projekt. Med tæller
  bogførte fakturaer, udgifter og andre indtægter samt Diverse posteringer
  og afskrivninger med projektkoden (de sidste uden moms, i en egen sektion).
  Annulleres en Diverse postering i hovedbogen, trækkes den ud af projektet
  igen.
- **Projektkontokort** ("Sagers kontokort"): Hvad kunden skylder på
  projektet — fakturaer, betalinger og udlæg i kronologisk rækkefølge med
  løbende saldo. Interne posteringer som afskrivninger er ikke med her.
- **Timeregistrering**: Log timer pr. projekt med en timesats. En
  registreret time påvirker aldrig bogføringen af sig selv — men man kan
  samle alle ikke-fakturerede timer for et projekt til én fakturakladde med
  ét klik ("Opret faktura af timer"), som derefter gennemgås og bogføres
  helt normalt.

## Anlægsaktiver

- Et anlægskartotek til større, langsigtede aktiver (maskiner, inventar
  osv.). Anskaffelsen bogføres, og der afskrives lineært (retlinet) pr.
  måned. Afskrivningen følger anskaffelsesdagen og fordeles på de rigtige
  regnskabsår, også når den køres samlet for flere måneder.
- Understøtter afhændelse (salg/kassation) af et aktiv, med automatisk
  bogført gevinst/tab i forhold til den bogførte, resterende værdi.
- Fuld afskrivningsplan pr. aktiv, forhåndsvisning af kommende
  afskrivninger og CSV-eksport af kartoteket.

## Lager

- Produktkartotek med lagerbeholdning, der automatisk trækkes ned når en
  faktura bogføres (og lægges tilbage ved en kreditnota).
- **Varemodtagelse**: Registrér varer der kommer ind (antal og evt.
  indkøbspris); kostprisen opdateres som gennemsnitspris, seneste pris eller
  uændret.
- **Lageroptælling**: Tæl lageret op (også pr. en tidligere dato) og få
  differencerne reguleret.
- **Lagerbevægelser**: Alle ændringer (salg, kreditnota, webbutik,
  modtagelse, optælling, manuel rettelse) logges pr. vare.
- **Lagerværdi**: Lagerets værdi (antal × kostpris) kan bogføres på en
  dato, så balancen viser lageret.
- Pluk- og pakkeliste, advarsel ved lav beholdning (minimumsgrænse pr.
  produkt), kostpris og bruttoavance pr. produkt, produktkategorier,
  EAN/stregkode-felt, salgshistorik pr. produkt og en top 10 over de bedst
  sælgende produkter.
- Ingen FIFO-værdiansættelse, ingen flere lagre/lokationer og ingen
  indkøbsordrer.

## Rapporter og eksport

- Resultatopgørelse, balance (med nøgletal: soliditetsgrad og forenklet
  likviditetsgrad), årsrapport (Danmark), momsrapport, aldersfordelt
  restanceliste, hovedbog, saldobalance og kontokort.
- CSV-eksport af hovedbog, resultatopgørelse, balance, momsrapport,
  kunder, fakturaer, udgifter, leverandører, lager og anlægskartotek.
- **Bilagsarkiv**: Hent alle udgiftsbilag for et år som én ZIP-fil med en
  CSV-oversigt (fx til revisor).
- **SAF-T-eksport** (Regnskab → Rapporter): Standardformatet for
  regnskabsdata til skattemyndighederne — det danske format for Danmark og
  Skatteetatens format for Norge.
- **E-faktura-eksport**: OIOUBL 2.1 og Peppol BIS 3, se under Fakturering.

## Brugere og sikkerhed

- Flere brugere med tre niveauer: **Minimal visning**, **Tilpasset
  visning** og **Maksimal visning**. Niveauet styrer adgangen til følsomme
  funktioner (kontoplan, Diverse postering, årsafslutning, brugerstyring,
  systemvedligehold). Nogle sider kræver desuden rollen administrator.
  En side man ikke har adgang til, forklarer hvorfor (manglende niveau eller
  rolle).
- **To-faktor login (2FA)**: Valgfri, standard TOTP (samme slags kode som
  Google Authenticator/Authy bruger), med engangs-gendannelseskoder. Hver
  bruger slår det selv til — og skifter sin egen adgangskode — på siden
  "Adgangskode og to-faktor-login" - knappen "⚙️ Opsætning" med
  brugernavnet, ved siden af "Log ud" (topmenu og sidemenu).
- **Log ind med MitID (tilvalg)**: Kræver, at installationen har en aftale med
  en MitID-broker (fx Criipto/Idura, Signicat eller NemLog-in), sat op af den
  der driver installationen. Så kan hver bruger knytte sit MitID til sin
  bruger én gang (på siden "Adgangskode og to-faktor-login", med sin
  nuværende adgangskode) og derefter
  logge ind med knappen "Log ind med MitID". Adgangskode og 2FA virker
  stadig. TinyCash gemmer kun MitID's faste id fra brokeren — ikke
  CPR-nummeret. Er der ingen broker sat op, findes knappen ikke.
- **Spærring ved forkerte forsøg**: Efter gentagne mislykkede login- eller
  2FA-forsøg spærres brugernavnet i 15 minutter.
- **Deaktivering af bruger**: En brugerkonto kan deaktiveres; en bruger der
  er logget ind, bliver smidt ud med det samme. Ændres en brugers
  adgangskode, logges brugerens åbne sessioner ud.
- **Logfiler** (System → Logfiler): revisionsspor, loginhistorik (også
  mislykkede forsøg og forkerte 2FA-koder), log over udsendt mail og
  fejllog.
- Brugeren logges automatisk ud efter en periode uden aktivitet.
- **Sikkerhedskopiering**: Krypterede, fulde databackups, med mulighed for
  automatisk ugentlig afsendelse pr. mail. En backup kan prøvegendannes i
  en isoleret kopi for at bevise at den virker, uden at røre det rigtige
  regnskab. Der er en "send testmail"-knap til at prøve mailopsætningen.
  Forsiden advarer, når den seneste backup er for gammel.
- **Menu-synlighed**: En administrator kan skjule menupunkter for
  bestemte brugerniveauer, for at gøre systemet enklere for nye/mindre
  tekniske brugere — dette er kun en menu-forenkling, ikke en reel
  adgangsbegrænsning (siderne kan stadig tilgås direkte via deres adresse,
  hvis brugerens niveau i øvrigt tillader det). Administratoren kan
  højreklikke direkte på et menupunkt — eller på et markeret
  formularfelt — for at skjule det for niveau 1 eller 2.
- **AI-support**: En administrator kan hente et "AI-udtræk" (databasens
  struktur og evt. programkoden som én tekstfil, uden regnskabsdata og uden
  adgangskoder/nøgler) til at give en AI-assistent ved fejlsøgning. Denne
  manual findes desuden offentligt på installationens ai_manual.php.

## Flere brugere samtidig

Ja — forskellige brugere kan sagtens redigere hver sin post samtidig uden
problemer. Der er DERIMOD ingen konfliktdetektion hvis to brugere åbner
PRÆCIS samme post (fx samme kunde) samtidig og begge gemmer — sidste
gemning vinder stille. De vigtigste bogføringshandlinger (fakturabogføring,
betaling, kreditnota, årsafslutning m.fl.) er dog beskyttet mod at samme
handling udføres to gange ved et dobbeltklik eller to samtidige forsøg.

## Kendte begrænsninger

Vær ærlig om disse, hvis en bruger spørger — TinyCash er bevidst afgrænset,
ikke et komplet ERP-system:

- **Ingen lønberegning.** Løn-modulet bogfører kun tallene fra en
  lønseddel, der er lavet i et lønsystem (Danløn, DataLøn m.fl.) eller af en
  revisor. TinyCash beregner ikke A-skat, AM-bidrag, ATP eller feriepenge,
  laver ikke lønsedler og indberetter ikke til eIndkomst — og der er ingen
  personaleadministration (fravær, ferie, kontrakter).
- **Ingen direkte afsendelse af e-fakturaer via NemHandel/Peppol.**
  OIOUBL- og Peppol-filerne genereres og valideres korrekt, men skal
  uploades manuelt et andet sted — systemet sender dem ikke selv gennem det
  officielle netværk (det ville kræve en aftale med en registreret
  "Access Point"-udbyder, som er en virksomhedsbeslutning, ikke noget
  softwaren kan løse på egen hånd).
- **Kun Danmarks landepakke er færdig.** Pakkerne for de øvrige lande er
  kladder: momsangivelsens felter, momskoder og rykkerregler er ikke
  gennemgået af en revisor i landet og skal kontrolleres, før man indberetter
  ud fra dem. Årsrapporten findes kun for Danmark, SAF-T kun for Danmark og
  Norge.
- **Ikke en fuld flervaluta-bogføring.** Der findes kun ÉN bogføringsvaluta
  ad gangen for hele regnskabet — ikke udenlandske bankkonti med egen saldo,
  og hovedbogen sporer ikke selve valutabeløbet pr. postering, kun beløbet i
  bogføringsvalutaen (plus kursgevinst/-tab ved betaling).
- **De landespecifikke rapporter kræver landets egen valuta.** Momsrapport,
  SAF-T, OIOUBL og EU-salgslisten findes kun, når bogføringsvalutaen er
  landets egen (fx DKK i Danmark); ellers er de lukket. Peppol-eksporten
  virker uanset valuta.
- **Gentagne/faste fakturaskabeloner er begrænset til 5 linjer.** En
  almindelig faktura og et tilbud har derimod en "Tilføj linje"-knap og
  understøtter et vilkårligt antal linjer.
- **Én kreditnota pr. faktura.** En faktura kan kun krediteres én gang
  (helt eller delvist).
- **Webbutik: Magento er ikke understøttet** (WooCommerce, Shopify,
  PrestaShop og TinyCash' eget format er). Refusioner fra WooCommerce og
  PrestaShop kommer ikke automatisk ind — kreditnotaen laves i TinyCash. Kun
  ordrer i bogføringsvalutaen modtages, og udbetalinger fra
  betalingsudbyderen afstemmes i bankafstemningen (med forslag), ikke via
  udbyderens egen rapport.
- **Ingen indberetning.** TinyCash laver tallene (moms, OSS, IOSS,
  listeindberetning, SAF-T, årsrapport), men indberetter ikke selv til
  skattemyndigheden eller Erhvervsstyrelsen.
- **Ikke (endnu) registreret som digitalt standard bogføringssystem** hos
  Erhvervsstyrelsen. Det er et mål, men blandt andet kontrol af virksomheden
  med MitID Erhverv (login med MitID findes kun som tilvalg via en broker) og
  afsendelse via NemHandel mangler. Spørg den der driver installationen om
  den aktuelle status.
- **Ingen kunde-/leverandørsammenlægning** af dubletter (systemet advarer
  kun om dem).
- **Bankintegration (PSD2) og AI-scanning af bilag kræver egne, betalte
  tredjeparts-konti** (henholdsvis Enable Banking og OpenAI), som den
  enkelte installation selv skal oprette og indtaste nøgler til. Uden det
  virker disse to funktioner slet ikke, men resten af systemet er upåvirket.
- **Ingen rigtig tidsplanlægning på serveren**: faste fakturaer og
  udgifter, automatisk backup m.m. kører, når nogen bruger systemet.
- **Menu-synlighed er kun kosmetisk**, se ovenfor.
- Systemet er selv-hostet — der er ingen central cloud-tjeneste, ingen
  automatisk opdatering, og databasesikkerhed/backup er installationens
  eget ansvar (om end værktøjerne til det findes indbygget).
