<?php

use App\Http\Middleware\AuthentifierJetonMcp;
use App\Mcp\Servers\OrdiSpaceAdminServer;
use Laravel\Mcp\Facades\Mcp;

// Serveur MCP de l'Admin (connecteur Claude) — lecture, et actions dans les modules confiés au jeton ;
// « Authorization: Bearer osmcp_… » créé dans l'Admin (Paramètres).
Mcp::web('/mcp', OrdiSpaceAdminServer::class)
    ->middleware([AuthentifierJetonMcp::class, 'throttle:120,1']);
