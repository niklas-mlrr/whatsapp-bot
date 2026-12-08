<?php

// The dashboard is the Vue SPA served by nginx; the backend only serves /api and /broadcasting.
//
// /broadcasting/auth is registered by BroadcastServiceProvider (web + auth:sanctum)
// and authorizes channels via routes/channels.php. Never add a route here that
// falls back to a default user: it let unauthenticated clients join private channels.
