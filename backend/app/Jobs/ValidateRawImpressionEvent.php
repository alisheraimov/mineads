<?php

namespace App\Jobs;

use App\Services\ImpressionValidationService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ValidateRawImpressionEvent implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $rawImpressionEventId
    ) {}

    public int $uniqueFor = 300;

    public function uniqueId(): string
    {
        return (string) $this->rawImpressionEventId;
    }

    public function handle(ImpressionValidationService $validator): void
    {
        $validator->validate($this->rawImpressionEventId);
    }
}
