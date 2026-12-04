<?php

namespace Cencori\Observe;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\StreamInterface;

/** @internal Keeps a copy of a streamed response as it is read, and reports it once at the end. */
final class RecordingStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private string $copy = '';
    private bool $done = false;
    /** @var callable(string): void */
    private $onEnd;

    public function __construct(private StreamInterface $stream, callable $onEnd)
    {
        $this->onEnd = $onEnd;
    }

    public function read(int $length): string
    {
        $chunk = $this->stream->read($length);
        if (strlen($this->copy) < 4_194_304) {
            $this->copy .= $chunk;
        }
        if ($this->stream->eof()) {
            $this->end();
        }
        return $chunk;
    }

    public function close(): void
    {
        $this->end();
        $this->stream->close();
    }

    public function __destruct()
    {
        $this->end();
    }

    private function end(): void
    {
        if (!$this->done) {
            $this->done = true;
            ($this->onEnd)($this->copy);
        }
    }
}
