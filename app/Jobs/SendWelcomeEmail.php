<?php

namespace App\Jobs;

use App\Mail\WelcomeMail;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class SendWelcomeEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Retry the job up to 3 times before it lands in failed_jobs.
     */
    public int $tries = 3;

    /**
     * SerializesModels stores only the user's id in the payload and
     * re-fetches the model when the worker runs the job.
     */
    public function __construct(public User $user) {}

    public function handle(): void
    {
        // Proof the side effect fired — tail storage/logs/laravel.log.
        Log::info('SendWelcomeEmail handled for user '.$this->user->id);

        // DEMO_SLEEP: hold the job "in flight" to demonstrate the double-run
        // when a second worker picks it up after retry_after elapses.
        if ($seconds = (int) env('DEMO_SLEEP', 0)) {
            sleep($seconds);
        }

        // DEMO_FAIL: throw so the audience can watch attempts climb and the
        // job land in failed_jobs after $tries is exhausted.
        if (env('DEMO_FAIL', false)) {
            throw new RuntimeException('DEMO_FAIL is enabled — failing on purpose to demonstrate retries.');
        }

        Mail::to($this->user->email)->send(new WelcomeMail($this->user));
    }
}
