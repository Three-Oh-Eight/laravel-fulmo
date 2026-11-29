<?php

declare(strict_types=1);

namespace ThreeOhEight\Fulmo\Consent;

/**
 * The national act that implements ePrivacy Directive 2002/58/EC art. 5(3)
 * (storing or accessing information on terminal equipment, the cookie rule)
 * for each EEA country, as in force in November 2026.
 *
 * Names are the official short title in the national language when it uses
 * Latin script, else the official law number. They carry no article numbers
 * and do not depend on the visitor's locale. Keyed by ISO 3166-1 alpha-2
 * code, alphabetical. The EU outermost regions with their own ISO code (GF,
 * GP, MF, MQ, RE, YT) carry the French rule and Åland (AX) the Finnish one;
 * BL and PM are not EU territory and have no entry.
 *
 * Estonia (EE) deliberately has no entry: it has no national act that its
 * regulator cites for the cookie rule (it applies the ePrivacy Directive
 * directly), so the banner keeps the strategy text there.
 */
final class CookieLaw
{
    /**
     * @var array<string, string>
     */
    public const array NAMES = [
        // https://www.ris.bka.gv.at/GeltendeFassung.wxe?Abfrage=Bundesnormen&Gesetzesnummer=20011678
        'AT' => 'TKG 2021',
        // Åland: the Finnish rule.
        'AX' => 'Laki sähköisen viestinnän palveluista',
        // https://www.ejustice.just.fgov.be/eli/wet/2018/07/30/2018040581/justel
        'BE' => 'Wet van 30 juli 2018',
        // https://www.mtc.government.bg/sites/default/files/electronic_commerce_act-en_kym_26.02.2019.pdf
        'BG' => 'Electronic Commerce Act',
        // https://www.cylaw.org/nomoi/enop/non-ind/2004_1_112/full.html
        'CY' => 'Law 112(I)/2004',
        // https://www.e-sbirka.cz/sb/2005/127
        'CZ' => 'Zákon o elektronických komunikacích',
        // https://www.gesetze-im-internet.de/ttdsg/__25.html
        'DE' => 'TDDDG',
        // https://www.retsinformation.dk/eli/lta/2011/1148/pdf
        'DK' => 'Cookiebekendtgørelsen',
        // https://www.boe.es/buscar/act.php?id=BOE-A-2002-13758
        'ES' => 'LSSI',
        // https://kyberturvallisuuskeskus.fi/sites/default/files/media/file/Lippupiste%20Oy.pdf
        'FI' => 'Laki sähköisen viestinnän palveluista',
        // https://www.cnil.fr/fr/cookies-et-autres-traceurs/regles/cookies/que-dit-la-loi
        'FR' => 'Loi Informatique et Libertés',
        // The French outermost regions with their own ISO code: the French rule.
        'GF' => 'Loi Informatique et Libertés',
        'GP' => 'Loi Informatique et Libertés',
        // https://www.dpa.gr/el/enimerwtiko/thematikes_enotites/electronikesepikoinwnies/cookies/cookies_diadiktuo_cookies
        'GR' => 'Law 3471/2006',
        // https://narodne-novine.nn.hr/clanci/sluzbeni/2022_07_76_1116.html
        'HR' => 'Zakon o elektroničkim komunikacijama',
        // https://njt.hu/jogszabaly/2003-100-00-00
        'HU' => '2003. évi C. törvény',
        // https://www.irishstatutebook.ie/eli/2011/si/336
        'IE' => 'S.I. No. 336/2011',
        // https://adverts.stjornartidindi.is/A_nr_70_2022.pdf
        'IS' => 'Fjarskiptalög',
        // https://www.garanteprivacy.it/home/docweb/-/docweb-display/print/9677876
        'IT' => 'Codice Privacy',
        // https://www.gesetze.li/chrono/pdf/2023216000
        'LI' => 'Kommunikationsgesetz',
        // https://e-seimas.lrs.lt/rs/actualedition/TAIS.232036/CDCbVvSHKe/format/ISO_PDF/
        'LT' => 'Elektroninių ryšių įstatymas',
        // https://cnpd.public.lu/content/dam/cnpd/fr/dossiers-thematiques/cookies/CNPD-LD-Cookies.pdf
        'LU' => 'Loi du 30 mai 2005',
        // https://likumi.lv/ta/id/96619
        'LV' => 'Informācijas sabiedrības pakalpojumu likums',
        'MF' => 'Loi Informatique et Libertés',
        'MQ' => 'Loi Informatique et Libertés',
        // https://idpc.org.mt/?p=1445
        'MT' => 'S.L. 586.01',
        // https://wetten.overheid.nl/BWBR0009950/2026-07-01#Hoofdstuk11_Artikel11.7a
        'NL' => 'Telecommunicatiewet',
        // https://lovdata.no/dokument/NL/lov/2024-12-13-76
        'NO' => 'Ekomloven',
        // https://eli.gov.pl/eli/DU/2024/1221/ogl/pol/pdf
        'PL' => 'Prawo komunikacji elektronicznej',
        // https://www.pgdlisboa.pt/leis/lei_mostra_estrutura.php?tabela=leis&nid=707
        'PT' => 'Lei n.º 41/2004',
        'RE' => 'Loi Informatique et Libertés',
        // https://legislatie.just.ro/Public/DetaliiDocument/214211
        'RO' => 'Legea nr. 506/2004',
        // https://www.riksdagen.se/sv/dokument-och-lagar/dokument/svensk-forfattningssamling/lag-2022482-om-elektronisk-kommunikation_sfs-2022-482/
        'SE' => 'Lag om elektronisk kommunikation',
        // https://pisrs.si/api/datoteke/integracije/358466648
        'SI' => 'ZEKom-2',
        // https://www.teleoff.gov.sk/files/urad/odbory-oddelenia/odbor-statneho-dohladu-elektronickych-komunikacii/problematika-cookies/stanovisko-uradu-k-ziskavaniu-suhlasu/cookies-stanovisko_12-11-2025.pdf
        'SK' => 'Zákon o elektronických komunikáciách',
        'YT' => 'Loi Informatique et Libertés',
    ];

    /**
     * The banner sentence naming the national cookie law of an EEA country in
     * the given locale (fulmo::consent_banner.law_template), or null for a
     * null, empty, unknown or non-EEA country.
     */
    public static function label(?string $country, string $locale): ?string
    {
        $code = strtoupper(trim((string) $country));

        if ($code === '' || ! array_key_exists($code, self::NAMES)) {
            return null;
        }

        $label = trans('fulmo::consent_banner.law_template', ['law' => self::NAMES[$code]], $locale);

        return is_string($label) ? $label : null;
    }
}
