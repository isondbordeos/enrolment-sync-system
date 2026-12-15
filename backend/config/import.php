<?php

declare(strict_types=1);

/*
 * Settings for the enrolment import. Read in code with config('import.<key>').
 *
 * Each value can be overridden by an environment variable (in .env or
 * docker-compose.yml). env('NAME', default) returns the variable, or the
 * default if it isn't set.
 */
return [

    /*
     * The institution's time zone. CSV date-times have no UTC offset and are
     * read as local time in this zone, then stored in UTC. The brief fixes
     * this to Pacific/Auckland.
     */
    'timezone' => env('SYNC_TIMEZONE', 'Pacific/Auckland'),

    /*
     * How long an import that writes waits for another running import to
     * finish before giving up with "another import is already running".
     * Imports that write run one at a time, so they can't corrupt each other.
     */
    'lock_wait_seconds' => (int) env('SYNC_LOCK_WAIT_SECONDS', 30),

    /*
     * MCP server: how long a token from preview_import stays valid for
     * apply_import. After that the preview may be out of date, so the
     * agent (or person) must preview again.
     */
    'preview_token_ttl_minutes' => (int) env('SYNC_PREVIEW_TOKEN_TTL_MINUTES', 60),

    /*
     * Address of the web UI, used to link from an MCP preview to the full
     * list of rows in the browser. Leave empty to omit the link.
     */
    'frontend_url' => env('FRONTEND_URL'),

];
