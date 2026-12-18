<?php

declare(strict_types=1);

namespace App\DTOs;

use SensitiveParameter;

final readonly class CreateSecretData
{
    /**
     * Create a new DTO instance.
     */
    public function __construct(
        #[SensitiveParameter] public string $content,
        #[SensitiveParameter] public ?string $passphrase,
        public int $ttl,
    ) {
        //
    }
}
