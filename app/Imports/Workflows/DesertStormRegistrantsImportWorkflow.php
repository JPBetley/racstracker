<?php

namespace App\Imports\Workflows;

use App\Imports\Contracts\ImportWorkflow;
use App\Jobs\Imports\FetchDesertStormRegistrants;
use App\Jobs\Imports\ImportStep;
use App\Models\Import;

class DesertStormRegistrantsImportWorkflow implements ImportWorkflow
{
    /**
     * Get the steps that record the upcoming Desert Storm registrations from the game.
     *
     * @return array<int, ImportStep>
     */
    public function steps(Import $import): array
    {
        return [new FetchDesertStormRegistrants($import)];
    }
}
