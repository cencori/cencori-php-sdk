<?php

namespace Cencori\Agents;

/**
 * What a run can take besides text: messages with images and files.
 *
 *     Runner::run($agent, [Input::message(Input::text('What does this invoice owe?'), Input::file('invoice.pdf', $pdf))]);
 *
 * Same shape as OpenAI's Responses input. Images reach models that can see them; PDFs and
 * text files are read on Cencori and given to the model as text.
 */
final class Input
{
    private const TYPES = [
        'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'webp' => 'image/webp', 'gif' => 'image/gif', 'csv' => 'text/csv', 'json' => 'application/json',
        'md' => 'text/markdown', 'txt' => 'text/plain',
    ];

    /** A user message from content parts. */
    public static function message(array ...$parts): array
    {
        return ['role' => 'user', 'content' => $parts];
    }

    public static function text(string $text): array
    {
        return ['type' => 'input_text', 'text' => $text];
    }

    /** An image part from a URL or a data URL. $detail: 'auto', 'low' or 'high'. */
    public static function image(string $url, ?string $detail = null): array
    {
        return ['type' => 'input_image', 'image_url' => $url] + ($detail !== null ? ['detail' => $detail] : []);
    }

    /** A file part from raw bytes. */
    public static function file(string $filename, string $bytes, ?string $mimeType = null): array
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $type = $mimeType ?? self::TYPES[$ext] ?? 'application/octet-stream';
        return ['type' => 'input_file', 'filename' => $filename, 'file_data' => "data:{$type};base64," . base64_encode($bytes)];
    }

    /** @internal The text in an input, for guardrails. */
    public static function textOf(string|array $input): string
    {
        if (is_string($input)) {
            return $input;
        }
        $parts = [];
        foreach ($input as $item) {
            $content = $item['content'] ?? '';
            if (is_string($content)) {
                $parts[] = $content;
                continue;
            }
            foreach ((array) $content as $part) {
                if (($part['type'] ?? null) === 'input_text') {
                    $parts[] = (string) ($part['text'] ?? '');
                }
            }
        }
        return implode("\n", $parts);
    }
}
