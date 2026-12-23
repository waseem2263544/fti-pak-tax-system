<?php

return [

    /*
     * Where the office printer's "Scan to OneDrive" button saves its files.
     * Opened from the sidebar and the dashboard. OneDrive decides who can see
     * it, so staff need the folder shared with them.
     */
    'scans' => env('SCANS_FOLDER_URL', 'https://fairtaxinternational-my.sharepoint.com/personal/waseem_fairtaxint_com/Documents/Scans'),

];
