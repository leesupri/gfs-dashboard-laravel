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

];
