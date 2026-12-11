<?php

namespace SyrtisSymfonyClient\Api\Controller;

use DateTime;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use SyrtisSymfonyClient\DependencyInjection\SyrtisSymfonyClientExtension;
use SyrtisSymfonyClient\Repository\SyrtisConversationRepository;
use SyrtisSymfonyClient\Service\SyrtisConversationService;
use Wexample\SymfonyAiConversation\Helper\AgentToolTurnHelper;
use Wexample\SymfonyAiConversation\Service\AgentConversationService;
use Wexample\SymfonyApi\Api\Attribute\ApiAccess;
use Wexample\SymfonyApi\Api\Class\ApiResponse;
use Wexample\SymfonyApi\Api\Controller\AbstractApiController;
use Wexample\SymfonyConversation\Entity\Conversation;
use Wexample\SymfonyConversation\Entity\ConversationMessage;
use Wexample\SymfonyConversation\Entity\UserConversationParticipant;
use Wexample\SymfonyConversation\Repository\MessageRepository;

/**
 * Where Syrtis pushes what a session produces: a node of the app's scenario
 * posts here — one `message`, or the `messages` of a turn, an answer and the
 * tools it calls —, and each becomes a line of the conversation written by its
 * agent, which the app's live topics carry to the browser from there.
 *
 * The call carries a secret the scenario was given, in place of a signature.
 * A session the app does not hold is answered as ignored, not as an error: the
 * same account runs other scenarios on Syrtis, and the scenario's node has no
 * use for a failure it cannot act on.
 */
#[Route(path: 'api/syrtis/', name: 'api_syrtis_')]
#[ApiAccess(ApiAccess::CONTROLLER, "the secret the scenario was given, compared in constant time")]
class SyrtisCallbackController extends AbstractApiController
{
    final public const string HEADER_SECRET = 'X-Syrtis-Secret';

    /** What Syrtis calls a message written by the account, which the app already holds. */
    final public const string ORIGIN_USER = 'user';

    final public const string CONTENT_TYPE_TOOL_CALL = 'ai/tool_call';
    final public const string CONTENT_TYPE_ERROR = 'process/error';

    /**
     * What the scenario heard of a voice the person sent (agent-chat's
     * HEAR): their words, put in their voice's line — not a line of the
     * agent's.
     */
    final public const string NAME_HEARD = 'heard';

    #[Route(path: 'message', name: 'message', methods: [Request::METHOD_POST])]
    public function message(
        Request $request,
        SyrtisConversationRepository $conversations,
        MessageRepository $messages,
        AgentConversationService $agentConversations,
        SyrtisConversationService $syrtisConversations,
        #[Autowire(param: SyrtisSymfonyClientExtension::PARAMETER_CALLBACK_SECRET)]
        string $secret,
    ): ApiResponse {
        if (! hash_equals($secret, (string) $request->headers->get(self::HEADER_SECRET))) {
            return self::apiResponseError(message: 'Not from Syrtis.', code: Response::HTTP_FORBIDDEN);
        }

        $payload = $request->toArray();
        $remotes = $payload['messages'] ?? [$payload['message'] ?? null];

        if (! is_string($payload['session'] ?? null) || ! is_array($remotes) || ! $remotes) {
            return self::apiResponseError(message: 'A push names its session and carries its messages.');
        }

        foreach ($remotes as $remote) {
            if (! is_array($remote) || ! is_string($remote['id'] ?? null)) {
                return self::apiResponseError(message: 'Each message carries an id.');
            }
        }

        $conversation = $conversations->findOneByRemoteId($payload['session']);

        if (! $conversation) {
            return self::apiResponseSuccess(data: ['ignored' => true]);
        }

        // The session lacks its context — reset, purged —: no line of the
        // conversation, the context sent again with the turn it stopped.
        if (in_array(SyrtisConversationService::MESSAGE_CONTEXT_REQUIRED, array_column($remotes, 'name'), true)) {
            $syrtisConversations->resendWithContext($conversation);

            return self::apiResponseSuccess(data: ['contextSent' => true]);
        }

        $agent = $agentConversations->agentParticipant($conversation);
        $ids = [];
        // The calls of one push are those the agent made together: a turn,
        // each told its place in it (AgentToolTurnHelper).
        $calls = array_column(array_filter($remotes, static fn (array $remote): bool => self::CONTENT_TYPE_TOOL_CALL === ($remote['contentType'] ?? null)), 'id');

        foreach ($remotes as $remote) {
            // Already held — the account's own turn, or a message pushed twice.
            if (self::ORIGIN_USER === ($remote['origin'] ?? null)
                || $messages->findOneBy(['providerMessageIdentifier' => $remote['id']])) {
                continue;
            }

            // What was heard of their voice: the words of its line.
            if (self::NAME_HEARD === ($remote['name'] ?? null)) {
                if ($voice = self::voiceLineOf($conversation, $messages)) {
                    $voice->setBody(self::bodyOf($remote, $calls));
                    $messages->save($voice);
                    $ids[] = (string) $voice->getId();
                }

                continue;
            }

            $message = $messages->createNewMessage(
                $conversation,
                self::typeOf($remote),
                self::bodyOf($remote, $calls),
                $agent,
            );
            $message->setProviderMessageIdentifier($remote['id']);

            if (is_string($remote['dateCreated'] ?? null) && '' !== $remote['dateCreated']) {
                $message->setDateCreated(new DateTime($remote['dateCreated']));
            }

            $conversation->setDateLastMessage($message->getDateCreated());
            $conversation->setTurnCount($conversation->getTurnCount() + 1);
            $messages->save($message);
            $ids[] = (string) $message->getId();
        }

        return $ids
            ? self::apiResponseSuccess(data: ['ids' => $ids])
            : self::apiResponseSuccess(data: ['ignored' => true]);
    }

    /**
     * The person's last line sent with files and no words, among the latest
     * of the conversation: the voice the scenario heard. None, when they
     * wrote since or sent none.
     */
    private static function voiceLineOf(Conversation $conversation, MessageRepository $messages): ?ConversationMessage
    {
        foreach ($messages->findBy(['conversation' => $conversation], ['dateCreated' => 'DESC'], 10) as $line) {
            if (! $line->getAuthor() instanceof UserConversationParticipant) {
                continue;
            }

            return '' === trim((string) $line->getBody()) && [] !== $line->getAttachments() ? $line : null;
        }

        return null;
    }

    /**
     * A message's content as its line holds it; a call made with others
     * placed among them.
     *
     * @param array<string, mixed> $remote
     * @param list<string> $calls The ids of the calls pushed together, in order.
     */
    private static function bodyOf(array $remote, array $calls): string
    {
        $content = $remote['content'] ?? null;

        if (self::CONTENT_TYPE_ERROR === ($remote['contentType'] ?? null)) {
            return self::errorSentenceOf($content);
        }
        $index = array_search($remote['id'], $calls, true);
        // Read as objects, not arrays: an empty `arguments: {}` written back
        // as `[]` is a list to the page, not the arguments it was.
        $call = false !== $index && is_string($content) ? json_decode($content, false) : null;

        if (false !== $index && count($calls) > 1 && $call instanceof \stdClass) {
            $content = (object) AgentToolTurnHelper::place(get_object_vars($call), $index, $calls);
        }

        return is_string($content) ? $content : json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * An error's line, as every error line of a conversation reads: the
     * sentence the norm gives it (`process/error`'s `message`), its details
     * left in the session they came from.
     */
    private static function errorSentenceOf(mixed $content): string
    {
        $error = is_string($content) ? json_decode($content, true) : $content;

        if (is_array($error) && is_string($error['message'] ?? null) && '' !== $error['message']) {
            return $error['message'];
        }

        return is_string($content) ? $content : json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, mixed> $remote
     */
    private static function typeOf(array $remote): string
    {
        return match ($remote['contentType'] ?? null) {
            self::CONTENT_TYPE_TOOL_CALL => ConversationMessage::TYPE_TOOL,
            self::CONTENT_TYPE_ERROR => ConversationMessage::TYPE_ERROR,
            default => ConversationMessage::TYPE_TEXT,
        };
    }
}
