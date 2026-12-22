<?php

return [

    /*
    | The expected format of national IDs, by country code. Set the country to an
    | empty value to accept any format. A matching format does not prove identity.
    */

    'national_id_country' => env('NATIONAL_ID_COUNTRY', 'EG'),

    'national_id_formats' => [
        // Century, birth date as YYMMDD, then seven digits.
        'EG' => '/\A[23]\d{2}(0[1-9]|1[0-2])(0[1-9]|[12]\d|3[01])\d{7}\z/',
    ],

];
