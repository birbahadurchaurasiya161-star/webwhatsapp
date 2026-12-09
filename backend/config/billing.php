<?php

/*
|--------------------------------------------------------------------------
| Billing / subscriptions (Step 34) — docs/BILLING.md
|--------------------------------------------------------------------------
*/

return [

    // Trial ख़त्म / grace ख़त्म होने पर यह plan (price 0)
    'free_plan' => 'free',

    // Period ख़त्म होने के बाद payment के लिए कितने दिन (past_due) — फिर Free
    'grace_days' => 7,

    // Payment request (order) कितने दिन खुला रहे
    'order_expiry_days' => 7,

    // Plan features — key => [label, description]। Plan के features JSON में इन्हीं keys पर true/false।
    'features' => [
        'campaigns' => ['WhatsApp campaigns', 'Send bulk template messages to contact lists'],
        'automation' => ['Automation', 'Auto-replies, keyword rules and follow-ups'],
        'integrations' => ['Integrations', 'Facebook Lead Ads, Instagram DMs and YouTube tracking'],
        'design_editor' => ['Design editor & asset library', 'Templates, stock photos and the image editor'],
        'reports_export' => ['Report export', 'Download marketing reports as CSV and PDF'],
        'custom_roles' => ['Custom roles', 'Create your own team roles and permissions'],
    ],

    // Limits — plan column => label
    'limits' => [
        'max_users' => 'Team members',
        'max_whatsapp_numbers' => 'WhatsApp numbers',
        'max_contacts' => 'Contacts',
        'max_leads' => 'Leads',
        'max_campaigns_per_month' => 'Campaigns per month',
    ],

    // Manual payment confirm के तरीके (gateway नहीं है — super admin पैसे मिलने की पुष्टि करता है)
    'payment_methods' => ['bank_transfer', 'upi', 'cash', 'cheque', 'other'],

];
