<?php

return [

    /*
     * Where the office printer's "Scan to OneDrive" buttons save: the Scans
     * folder in the connected Microsoft account's own OneDrive. The Scans page
     * works on this folder only, never on the rest of that OneDrive.
     */
    'scans_drive'  => env('SCANS_DRIVE_ID', 'b!4NoW9Rr0MUeIYjyUgVRoty7jKc5jmq1AiieVF9pnRO8RshLhCgAeRrfl8_lYTu3S'),
    'scans_folder' => env('SCANS_FOLDER_ID', '01XJX5EOXTD3Z2QJEWWBAJH5363J64PSEV'),

];
