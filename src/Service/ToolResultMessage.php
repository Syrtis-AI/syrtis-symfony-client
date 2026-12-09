<?php

namespace SyrtisSymfonyClient\Service;

use SyrtisClient\Entity\Message;
use Wexample\SymfonyConversation\Entity\ConversationMessage;

/**
 * A tool line of a conversation with an agent is one of two things, both json in its body:
 * what the agent called — `name`, `arguments` —, written when Syrtis pushes
 * the call; what the page answered — `tool`, `callId`, `results`, the
 * `arguments` of the call it answers, and how to use the answer (`usage`) —,
 * written when the page sends it. This reads the second, and writes it as Syrtis
 * takes it: the same shape the Syrtis manager sends back.
 */
final class ToolResultMessage
{
    final public const string NAME = 'tool_result';
    final public const string STAMP_TOOL_RESULT = 'tool_result';
    final public const string STAMP_HISTORY = 'history';

    /**
     * @return array{tool: string, callId: string, results: array, arguments?: array, toolCallId?: string, usage?: list<string>}|null Null
     *     for a tool message that is a call, or says nothing readable.
     */
    public static function read(ConversationMessage $message): ?array
    {
        $body = json_decode((string) $message->getBody(), true);

        if (! is_array($body) || ! is_string($body['tool'] ?? null) || ! is_string($body['callId'] ?? null)) {
            return null;
        }

        return [
            'tool' => $body['tool'],
            'callId' => $body['callId'],
            'results' => is_array($body['results'] ?? null) ? $body['results'] : [],
            // What was asked, for an answer read alone (AgentToolTurnService).
            ...(is_array($body['arguments'] ?? null) ? ['arguments' => $body['arguments']] : []),
            // The call it answers, by Syrtis's id of it: handed back to the model
            // as that call's own answer.
            ...(is_string($body['toolCallId'] ?? null) ? ['toolCallId' => $body['toolCallId']] : []),
            // How to use what was answered, as the tool itself says it
            // (symfony-ai-conversation, AgentPageAnswerService): a scenario
            // shows it beside the answer.
            ...(is_array($body['usage'] ?? null) ? ['usage' => array_values(array_filter($body['usage'], is_string(...)))] : []),
        ];
    }

    /**
     * @param array{tool: string, callId: string, results: array, arguments?: array, toolCallId?: string, usage?: list<string>} $result
     *
     * @return array<string, mixed>
     */
    public static function toSyrtis(array $result): array
    {
        return [
            'content' => json_encode($result + ['count' => count($result['results'])], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            // A value, read as one: its type says it, the scenario reading
            // it as data — words would be read as text.
            'contentType' => Message::CONTENT_TYPE_JSON,
            'name' => self::NAME,
            'stamps' => [self::STAMP_TOOL_RESULT, 'tool:' . $result['tool'] . ':result', self::STAMP_HISTORY],
        ];
    }
}
