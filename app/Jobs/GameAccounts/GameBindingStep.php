<?php

namespace App\Jobs\GameAccounts;

use App\Enums\GameBindingStatus;
use App\LastWar\Game\Exceptions\GameClientException;
use App\Models\GameAccountBinding;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * One game-facing step of the web bind wizard.
 *
 * Steps never retry on their own: a second attempt would email a second code or kick
 * the account off again, so a failure is handed back to the admin to retry from the
 * wizard instead.
 */
abstract class GameBindingStep implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /**
     * Stays under the managed queue's ~90s ceiling; a guest login plus its init wait fits well inside.
     */
    public int $timeout = 85;

    public function __construct(public GameAccountBinding $binding)
    {
        //
    }

    /**
     * The in-flight state the wizard put the bind in before dispatching this step.
     */
    abstract protected function claims(): GameBindingStatus;

    /**
     * Talk to the game and move the bind on.
     *
     * @throws GameClientException
     */
    abstract protected function run(): void;

    public function handle(): void
    {
        $this->binding->refresh();

        // The admin restarted the step, or the wizard already gave up on this run.
        if ($this->binding->status !== $this->claims()) {
            return;
        }

        try {
            $this->run();
        } catch (GameClientException $e) {
            $this->binding->fail($this->explain($e));
        }
    }

    /**
     * Anything other than a game failure (a crash, the worker timing out) still lets the admin retry.
     */
    public function failed(?Throwable $e): void
    {
        $binding = $this->binding->fresh();

        if ($binding?->status === $this->claims()) {
            $binding->fail(__('Something went wrong talking to the game. Please try again.'));
        }
    }

    /**
     * Turn a game failure into something the admin can act on.
     */
    protected function explain(GameClientException $e): string
    {
        return $e->getMessage();
    }
}
