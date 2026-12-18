<?php
declare(strict_types=1);
// S3: confirm by email and held bookings. Keys are prefixed s3_.
return [
    'hu' => [
        's3_step' => 'Megerősítés',
        's3_held' => 'Majdnem kész: küldtünk egy e-mailt. Az időpontot a benne lévő linken tudod megerősíteni.',
        's3_confirmed' => 'Megerősítetted a foglalást.',
        's3_hold_note' => 'Az időpont addig van lefoglalva, amíg meg nem erősíted. Ha nem erősíted meg időben, felszabadul.',
        's3_confirm' => 'Megerősítem a foglalást',
        's3_mail_hold' => 'Megerősítésre vár ez az időpont:',
        's3_mail_hold_subject' => 'Erősítsd meg a foglalást: %s',
        's3_mail_open' => 'Erősítsd meg %d percen belül ezen az oldalon (a gombot kell megnyomnod), különben az időpont felszabadul. A linket ne add tovább:',
    ],
    'en' => [
        's3_step' => 'Confirm',
        's3_held' => 'Almost done: we sent you an email. Confirm the time with the link in it.',
        's3_confirmed' => 'You confirmed the booking.',
        's3_hold_note' => 'The time is held for you until you confirm it. If you do not confirm in time, it is released.',
        's3_confirm' => 'Confirm my booking',
        's3_mail_hold' => 'This time is waiting for your confirmation:',
        's3_mail_hold_subject' => 'Please confirm your booking: %s',
        's3_mail_open' => 'Confirm within %d minutes on this page (press the button), or the time is released. Do not share this link:',
    ],
];
