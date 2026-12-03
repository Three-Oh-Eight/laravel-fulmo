<?php

declare(strict_types=1);

/*
| The Fulmo consent banner's copy, served by the consent config route as
| translations.strings. The keys are the banner's own; a key left out keeps
| the bundle's built-in text. The link targets come from
| fulmo-forwarder.banner. Publish with the fulmo-lang tag to adapt the copy
| to what your site actually collects.
*/

return [
    'modal_title' => 'Your cookie choices',
    'modal_description' => 'We measure how this site is used, without storing your IP address. Choose what you allow here; you can change it at any time under Cookie settings at the bottom of every page.',
    'modal_description_strict' => 'Nothing beyond what the site needs to work runs until you choose. Choose here whether we may measure how this site is used, without storing your IP address. You can change it at any time under Cookie settings at the bottom of every page.',
    'accept_all' => 'Accept all',
    'reject_all' => 'Reject all',
    'save_choices' => 'Save my choices',
    'privacy_link' => 'Privacy',
    'imprint_link' => 'Cookie policy',
    'required' => 'always on',
    'optout_text' => 'We measure how this site is used, without your IP address or advertising cookies. You can turn this off under Cookie settings.',
    'optout_dnsm' => 'Do Not Sell or Share My Personal Information',
    'optout_ok' => 'OK',
    'region_detected' => 'Location: ',
    'strategy_strict_optin' => 'Strict privacy rules apply',
    'strategy_eu_standard' => 'The GDPR applies',
    'law_template' => 'Applicable law: :law and the GDPR',
    'strategy_us_optout' => 'US privacy laws apply',
    'strategy_notice_only' => 'Privacy notice',
    'tracker_id' => 'Consent ID',
    'manage_preferences' => 'Cookie settings',
    'gpc_locked' => 'Off because your browser sends a Global Privacy Control signal.',
    'categories' => [
        'core' => ['label' => 'Essential', 'desc' => 'Needed for the site to work and to remember your choices. Always on.'],
        'a' => ['label' => 'Statistics', 'desc' => 'Visit statistics: which pages are read, with the kind of browser and device and the country. Without your IP address. Also measures how fast pages load and respond on your device, without linking it to you.'],
        'sd' => ['label' => 'Scroll depth', 'desc' => 'How far pages are read, as part of the statistics.'],
        'om' => ['label' => 'Outbound clicks', 'desc' => 'Which links to other websites are clicked, as part of the statistics.'],
        'dl' => ['label' => 'Downloads', 'desc' => 'Which files are downloaded, as part of the statistics.'],
        'utm' => ['label' => 'Campaign source', 'desc' => 'The campaign keyword and ad variant of the link you followed. Which campaign brought you here is counted without this choice.'],
        'mk' => ['label' => 'Marketing', 'desc' => 'Lets us and our advertising partners measure our advertising and show you relevant ads.'],
        'rec' => ['label' => 'Recordings and heatmaps', 'desc' => 'Clicks, scrolling and form use, and a recording of the page, to improve the site. What you enter in form fields is never recorded.'],
    ],
];
