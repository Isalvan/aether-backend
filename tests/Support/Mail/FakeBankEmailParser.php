<?php

namespace Tests\Support\Mail;

use Closure;
use Flowt\Mail\Contracts\BankEmailParser;
use RuntimeException;

class FakeBankEmailParser implements BankEmailParser
{
    public bool $fail = false;

    public int $calls = 0;

    public ?Closure $duringParsing = null;

    /** @var list<string> */
    public array $texts = [];

    /** @var list<array<string, mixed>> */
    public array $movements = [];

    public function parse(string $text, string $receivedDate, string $apiKey, string $model, array $categories): array
    {
        $this->calls++;
        $this->texts[] = $text;
        if ($this->duringParsing !== null) {
            ($this->duringParsing)();
        }
        if ($this->fail) {
            throw new RuntimeException('Fallo simulado de IA; nunca se debe persistir esta respuesta.');
        }

        return $this->movements;
    }
}
