<?php

return [

    // Azure app registration behind SharePoint, Graph mail and the FBR notice
    // fetcher. These must be read through config() rather than env(): once
    // config is cached, env() returns null outside of config files, which
    // would blank the credentials and break token refresh silently.
    'microsoft' => [
        'client_id'     => env('MICROSOFT_CLIENT_ID', ''),
        'client_secret' => env('MICROSOFT_CLIENT_SECRET', ''),
        'redirect_uri'  => env('MICROSOFT_REDIRECT_URI', 'https://app.fairtaxint.com/auth/microsoft/callback'),
    ],

    'sharepoint' => [
        // The SharePoint site whose default document library the browser opens.
        'site' => env('SHAREPOINT_SITE', 'FairTaxInternational723'),

        // The folder the Documents browser opens at and treats as its root.
        // Operations/3. Clients — set to null to browse the whole library.
        'root_folder' => env('SHAREPOINT_ROOT_FOLDER', '01CC2DZ2K4AMXS7NOOSNAJ37X5YARIIZDF'),

        'root_label' => env('SHAREPOINT_ROOT_LABEL', 'Clients'),

        // Used to trim Graph's full drive path down to something readable.
        'root_path' => env('SHAREPOINT_ROOT_PATH', 'Operations/3. Clients'),
    ],


    // The password the firm standardises portal logins to, for the reset
    // button in the extension. Deliberately not a literal in the repository:
    // it unlocks a great many taxpayer accounts at once.
    'portal_reset' => [
        'password' => env('PORTAL_RESET_PASSWORD', ''),
    ],

    // Vercel, for asking fairtaxint.com to regenerate a page the moment a post
    // is published. Both values live in the environment: the secret is shared
    // with the site, and the URL changes if the site moves.
    /*
     * Where images uploaded here are served from.
     *
     * Blank, they are served off this app. Set to the website's own media
     * path, the website proxies them instead, so a post's images sit on the
     * same domain as the post - which is what search engines expect, and one
     * less domain for a reader's browser to negotiate with.
     */
    'site' => [
        'media_base' => env('SITE_MEDIA_BASE', ''),
    ],

    'vercel' => [
        'revalidate_url'    => env('VERCEL_REVALIDATE_URL', 'https://fairtaxint.com/api/revalidate'),
        'revalidate_secret' => env('VERCEL_REVALIDATE_SECRET', ''),
    ],

    'wht_mcp' => [
        // Secret embedded in the MCP connector URL. Empty disables the endpoint.
        'secret' => env('WHT_MCP_SECRET'),
        // Team member recorded as creating what Claude creates. Default: first admin.
        'actor_email' => env('FTI_MCP_ACTOR_EMAIL'),
    ],

    // Chat Deployed (deployed.pk): WhatsApp sending for approved replies.
    'deployed' => [
        'send_url' => env('DEPLOYED_SEND_URL', 'https://deployed.pk/api/v1/messages'),
        'api_key'  => env('DEPLOYED_API_KEY'),
    ],


    'wht_api' => [
        // Shared token for the read-only WHT endpoints used by the wht-psid skill.
        'token' => env('WHT_API_TOKEN'),
    ],


    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
