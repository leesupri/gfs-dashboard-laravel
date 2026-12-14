<?php

/*
|--------------------------------------------------------------------------
| Application identity (GFS Portal)
|--------------------------------------------------------------------------
| Names shown in page titles, the sidebar, footers, error pages, print layouts, exports and
| e-mails. Fixed on purpose and independent of APP_NAME: APP_NAME also names the session cookie
| and the cache prefix, so changing it would sign every user out.
|
| The public address is APP_URL (https://portal.pimsgundaling.com in production); e-mail links
| use it through App\Helpers\PublicUrl. "Quinos" names the POS system and its read-only database,
| not this application.
*/

return [

    'name' => 'GFS Portal',

    'full_name' => 'Gundaling Farmstead Portal',

    'description' => 'Integrated Business Management & Intelligence',

    'owner' => 'Gundaling Farmstead',

    'attribution' => 'Designed & Developed In-House by Gundaling Farmstead',

    /*
    | Release version, the single source of truth (footer, System Health, CHANGELOG.md). It is part of
    | the code, so every deploy shows the version of the code it runs. APP_VERSION in .env is no longer
    | read: an old value left there is ignored. Bump it with each release and add a CHANGELOG entry.
    */
    'version' => '1.1.2',

];
