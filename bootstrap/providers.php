<?php

use App\Providers\AppServiceProvider;
use Laravel\Mcp\Server\McpServiceProvider;

return [
    AppServiceProvider::class,
    // Enregistré explicitement : le déploiement FTP n'exécute pas
    // package:discover, donc le cache de découverte du serveur peut ignorer
    // ce paquet (la route /mcp renverrait alors 404).
    McpServiceProvider::class,
];
