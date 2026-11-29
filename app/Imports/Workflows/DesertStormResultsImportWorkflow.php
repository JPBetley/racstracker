<?php

namespace App\Imports\Workflows;

use App\Imports\Contracts\ImportWorkflow;
use App\Jobs\Imports\FetchDesertStormResults;
use App\Jobs\Imports\ImportStep;
use App\Models\Import;

class DesertStormResultsImportWorkflow implements ImportWorkflow
{
    /**
     * Get the steps that record the latest Desert Storm results from the game.
     *
     * @return array<int, ImportStep>
     */
    public function steps(Import $import): array
    {
        return [new FetchDesertStormResults($import)];
    }
}
