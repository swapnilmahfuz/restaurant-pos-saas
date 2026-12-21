<?php

return [
    // Request a demo opens WhatsApp chat with this number (international format, digits only).
    'whatsapp_number' => env('LANDING_WHATSAPP_NUMBER', '8801997509956'),
    'whatsapp_message' => 'Hello Stonebox Lab, I would like to request a demo.',
    // Public site of the software provider, linked in the footer of the customer table-ordering page.
    'provider_url' => env('LANDING_PROVIDER_URL', 'https://stoneboxlab.com'),
    // Host that serves staff sign-in and staff pages (for example staff.stoneboxlab.com). Empty = one host for everything.
    'staff_host' => env('STAFF_HOST'),
];
