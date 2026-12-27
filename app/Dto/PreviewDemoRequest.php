<?php

declare(strict_types=1);

namespace App\Dto;

use MonkeysLegion\Validation\Attributes\Length;
use MonkeysLegion\Validation\Attributes\NotBlank;
use MonkeysLegion\Validation\Attributes\Range;

final readonly class PreviewDemoRequest
{
    public function __construct(
        #[NotBlank]
        #[Length(min: 3, max: 60)]
        public string $label,
        #[Range(min: 1, max: 10)]
        public int $quantity,
        public bool $includeNote,
    ) {
    }
}
