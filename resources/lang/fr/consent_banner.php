<?php

declare(strict_types=1);

return [
    'modal_title' => 'Vos choix de cookies',
    'modal_description' => "Nous mesurons l'utilisation de ce site sans enregistrer votre adresse IP. Choisissez ici ce que vous autorisez ; vous pouvez modifier ce choix à tout moment via Paramètres des cookies, en bas de chaque page.",
    'modal_description_strict' => "Rien d'autre que ce dont le site a besoin pour fonctionner ne s'exécute tant que vous n'avez pas choisi. Choisissez ici si nous pouvons mesurer l'utilisation de ce site, sans enregistrer votre adresse IP. Vous pouvez modifier ce choix à tout moment via Paramètres des cookies, en bas de chaque page.",
    'accept_all' => 'Tout accepter',
    'reject_all' => 'Tout refuser',
    'save_choices' => 'Enregistrer mes choix',
    'privacy_link' => 'Confidentialité',
    'imprint_link' => 'Politique cookies',
    'required' => 'toujours actif',
    'optout_text' => "Nous mesurons l'utilisation de ce site sans votre adresse IP ni cookies publicitaires. Vous pouvez désactiver cela via Paramètres des cookies.",
    'optout_dnsm' => 'Ne pas vendre ni partager mes informations personnelles',
    'optout_ok' => 'OK',
    'region_detected' => 'Localisation : ',
    'strategy_strict_optin' => "Des règles de confidentialité strictes s'appliquent",
    'strategy_eu_standard' => "Le RGPD s'applique",
    'law_template' => "Droit applicable\u{00A0}: :law et le RGPD",
    'strategy_us_optout' => "Les lois américaines sur la vie privée s'appliquent",
    'strategy_notice_only' => 'Avis de confidentialité',
    'tracker_id' => 'ID de consentement',
    'manage_preferences' => 'Paramètres des cookies',
    'gpc_locked' => 'Désactivé, car votre navigateur envoie un signal Global Privacy Control.',
    'categories' => [
        'core' => ['label' => 'Essentiels', 'desc' => 'Nécessaires au fonctionnement du site et pour retenir vos choix. Toujours actifs.'],
        'a' => ['label' => 'Statistiques', 'desc' => "Statistiques de visite : les pages lues, avec le type de navigateur et d'appareil et le pays. Sans votre adresse IP. Mesure aussi la vitesse de chargement et de réponse des pages sur votre appareil, sans la relier à vous."],
        'sd' => ['label' => 'Profondeur de lecture', 'desc' => "Jusqu'où les pages sont lues, dans le cadre des statistiques."],
        'om' => ['label' => 'Clics sortants', 'desc' => "Les liens vers d'autres sites qui sont cliqués, dans le cadre des statistiques."],
        'dl' => ['label' => 'Téléchargements', 'desc' => 'Les fichiers téléchargés, dans le cadre des statistiques.'],
        'utm' => ['label' => 'Source de campagne', 'desc' => 'Le mot-clé de campagne et la variante d\'annonce du lien suivi. La campagne qui vous a amené ici est comptée sans ce choix.'],
        'mk' => ['label' => 'Marketing', 'desc' => 'Nous permet, à nous et à nos partenaires publicitaires, de mesurer nos publicités et de vous montrer des annonces pertinentes.'],
        'rec' => ['label' => 'Enregistrements et cartes de chaleur', 'desc' => 'Clics, défilement et utilisation des formulaires, ainsi qu’un enregistrement de la page, pour améliorer le site. Ce que vous saisissez dans les champs de formulaire n’est jamais enregistré.'],
    ],
];
