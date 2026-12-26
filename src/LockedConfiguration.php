<?php

namespace MinecraftManager;

use App\Models\Server;
use App\Services\Servers\ServerConfigurationStructureService;

/** Wings reads this configuration before every start and refuses suspended servers. The panel itself stays usable. */
final class LockedConfiguration extends ServerConfigurationStructureService
{
    protected function returnFormat(Server $server): array
    {
        $configuration = parent::returnFormat($server);
        $configuration['suspended'] = $configuration['suspended'] || Operations::locked($server->uuid);

        return $configuration;
    }
}
