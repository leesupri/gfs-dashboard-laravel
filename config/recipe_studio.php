<?php

/*
|--------------------------------------------------------------------------
| Recipe Studio (GFS Portal v1.1.0) — Phase 0 foundation
|--------------------------------------------------------------------------
|
| Design: docs/recipe-studio/README.md
|
| This flag ONLY marks whether the module may be switched on once later phases
| ship routes and screens. In Phase 0 there are no routes, pages, navigation
| entries, permissions, tables or jobs behind it, so turning it on changes
| nothing.
|
| It is NOT an authorisation switch. Access will always require the explicit
| per-staff permissions in security_permissions (recipeStudio.*), granted by an
| administrator. Enabling the module grants nobody anything.
|
| Recipe Studio never writes to Quinos (reports_mysql). All of its data will
| live in the GFS application database.
|
| Read through config() only, so the value survives `php artisan config:cache`.
|
*/

return [

    'enabled' => (bool) env('RECIPE_STUDIO_ENABLED', false),

];
