<?php

namespace Cencori\Agents;

/**
 * Handing a conversation to a person.
 *
 * Give an agent Human::handoff() and it can pass the conversation to your team: it says
 * so, then goes quiet. While a person handles it, the user's messages are kept for them
 * (the run returns withHuman instead of an answer). Your team replies with Human::reply()
 * and hands it back with Human::release(); it also goes back on its own after 30 quiet
 * minutes.
 */
final class Human
{
    public const HANDOFF_TOOL = 'handoff_to_human';

    /**
     * The tool that hands the conversation to your team.
     *
     * @param callable(string $sessionId, string $reason, RunContext $rc): void|null $onHandoff tell your team
     */
    public static function handoff(?string $description = null, ?callable $onHandoff = null): Tool
    {
        return Tool::fromSchema(
            self::HANDOFF_TOOL,
            $description ?? "Hand this conversation to a person on the team. Use it when the user asks for a human, when they are upset, or when you can't help. Tell the user a person will reply here.",
            [
                'type' => 'object',
                'properties' => ['reason' => ['type' => 'string', 'description' => 'Why, in one sentence, for the person picking it up.']],
                'required' => ['reason'],
                'additionalProperties' => false,
            ],
            function (array $args, RunContext $rc) use ($onHandoff) {
                $reason = (string) ($args['reason'] ?? '');
                (new Transport($rc->options))->human($rc->sessionId, ['action' => 'handoff', 'reason' => $reason]);
                if ($onHandoff !== null) {
                    $onHandoff($rc->sessionId, $reason, $rc);
                }
                return "Handed to a person on the team. Tell the user, in one short sentence, that a person will reply here soon. Don't try to solve it yourself now.";
            },
        );
    }

    /** A person on your team replies (and keeps the conversation with them). Options: apiKey, baseUrl, httpClient. */
    public static function reply(string $sessionId, string $text, array $options = []): array
    {
        $body = (new Transport($options))->human($sessionId, ['action' => 'reply', 'text' => $text]);
        return $body['message'] ?? throw new AgentsError('The reply was not saved.');
    }

    /** Hand the conversation back to the agent. */
    public static function release(string $sessionId, array $options = []): void
    {
        (new Transport($options))->human($sessionId, ['action' => 'release']);
    }

    /** Who's handling the conversation: {handled_by, handoff, messages}; messages only after $after if given. */
    public static function status(string $sessionId, ?string $after = null, array $options = []): array
    {
        return (new Transport($options))->humanStatus($sessionId, $after);
    }
}
