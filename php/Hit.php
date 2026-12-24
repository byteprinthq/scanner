<?php

declare(strict_types=1);

namespace Scanner;

/** One thing that was seen in one file. */
final readonly class Hit
{
    /** From sure to a hint, and what each weighs in the list of the owner. */
    public const array LEVELS = ['sure' => 10000, 'likely' => 100, 'hint' => 1];

    public function __construct(
        public string $rule,
        public string $level,
        public ?string $inside = null,
        public ?string $proof = null,
        public ?string $name = null,
    ) {}
}
