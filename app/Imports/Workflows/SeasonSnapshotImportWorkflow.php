<?php

namespace App\Imports\Workflows;

use App\Imports\Contracts\ImportWorkflow;
use App\Jobs\Imports\FetchSeasonSnapshot;
use App\Jobs\Imports\ImportStep;
use App\Models\Import;

class SeasonSnapshotImportWorkflow implements ImportWorkflow
{
    /**
     * @return list<ImportStep>
     */
    public function steps(Import $import): array
    {
        return [
            new FetchSeasonSnapshot($import),
        ];
    }
}
