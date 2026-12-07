<?php

namespace App\Actions\Conductors;

use App\Models\ConductorAssignment;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class SaveWeekPlan
{
    public function __construct(
        private CreateConductorAssignment $createAssignment,
        private UpdateConductorAssignment $updateAssignment,
        private DeleteConductorAssignment $deleteAssignment,
    ) {}

    /**
     * Record a whole week of train conductors in one go.
     *
     * A week runs Sunday through Saturday. The leading Sunday is the MVP day —
     * the award is earned by the VS week that just finished, so it lands on the
     * first day of the week being planned rather than on a record of its own.
     * The first conductor listed for that Sunday is the MVP.
     *
     * The plan is authoritative for every day it lists: a conductor already on
     * record is kept, one no longer listed is removed, and a new one is added.
     *
     * @param  array<string, array<int, int|null>>  $assignments  Member IDs keyed by `Y-m-d`; null slots are left empty.
     * @return int The number of conductors on record for the listed days.
     */
    public function handle(Team $team, CarbonInterface $planStart, array $assignments): int
    {
        $mvpDay = $planStart->toDateString();

        return DB::transaction(function () use ($team, $assignments, $mvpDay): int {
            /**
             * Existing days are keyed through the model's date cast rather than
             * matched in SQL. The cast writes a full timestamp, so comparing a
             * bare `Y-m-d` in the database only lines up on some drivers.
             */
            $existing = $team->conductorAssignments()->get()
                ->groupBy(fn (ConductorAssignment $assignment): string => $assignment->assigned_on->toDateString());

            $written = 0;

            foreach ($assignments as $date => $memberIds) {
                // Keys are kept so slot 0 stays the MVP slot even if it is empty.
                $memberIds = array_unique(array_map(intval(...), array_filter($memberIds)));
                $onRecord = $existing->get($date, collect())->keyBy('member_id');
                $assignedOn = CarbonImmutable::parse($date);

                foreach ($onRecord as $memberId => $assignment) {
                    if (! in_array($memberId, $memberIds, true)) {
                        $this->deleteAssignment->handle($assignment);
                    }
                }

                foreach ($memberIds as $slot => $memberId) {
                    $member = $team->roster()->findOrFail($memberId);
                    $isMvp = $date === $mvpDay && $slot === 0;

                    if ($assignment = $onRecord->get($memberId)) {
                        $this->updateAssignment->handle($assignment, $member, $assignedOn, $isMvp);
                    } else {
                        $this->createAssignment->handle($team, $member, $assignedOn, $isMvp);
                    }

                    $written++;
                }
            }

            return $written;
        });
    }
}
