<?php

namespace SyrtisSymfonyClient\Service;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\User\UserInterface;
use SyrtisClient\Common\SyrtisClient;
use SyrtisClient\Entity\Message;
use SyrtisClient\Repository\SessionRepository as RemoteSessionRepository;
use SyrtisSymfonyClient\Entity\SyrtisConversation;
use SyrtisSymfonyClient\Interface\ScenarioResolverInterface;
use SyrtisSymfonyClient\Repository\SyrtisConversationRepository;
use Wexample\SymfonyAi\Service\AgentBackToolsService;
use Wexample\SymfonyAi\Service\AgentToolCatalogService;
use Wexample\SymfonyAiConversation\Service\AgentConversationService;
use Wexample\SymfonyConversation\Entity\ConversationMessage;
use Wexample\SymfonyConversation\Service\ConversationService;
use Wexample\SymfonyHelpers\Entity\Interfaces\UserEntityInterface;
use Wexample\SymfonyLoader\Service\AgentToolNoticeService;

/**
 * The conversations of people with Syrtis: the one held here, its two
 * participants — the person, the scenario's agent —, and what is sent there.
 *
 * Syrtis is asked for a session of its own the first time something is sent,
 * not when the conversation is opened here: a conversation nobody spoke in
 * costs it nothing.
 */
final readonly class SyrtisConversationService
{
    /** What names, for the scenario, where the person writes from. */
    public const string MESSAGE_CURRENT_PAGE = 'CURRENT_PAGE';

    /**
     * What marks, for the scenario, what the person wrote: where one of
     * their requests starts — what the agent did before it is folded in
     * its history, what it does since is read whole.
     */
    public const string STAMP_USER_INPUT = 'user_input';

    /**
     * What names, for the scenario, the tools the agent is given — the
     * page's and the server's (AgentToolCatalogService) —: its model
     * declares them as functions.
     */
    public const string MESSAGE_TOOLS = 'TOOLS';

    /**
     * What the session says when it lacks its context — `{missing: [names]}` —:
     * reset, purged, never sent. The context is sent again, with the turn it
     * stopped (`resendWithContext()`).
     */
    public const string MESSAGE_CONTEXT_REQUIRED = 'CONTEXT_REQUIRED';

    /**
     * What marks, for the scenario, a file the person sent: a sound —
     * a voice, to be heard (`voice`) — or any other (`file`).
     */
    public const string STAMP_VOICE = 'voice';

    public const string STAMP_FILE = 'file';

    public function __construct(
        private SyrtisClient $client,
        private SyrtisConversationRepository $conversations,
        private ConversationService $conversationService,
        private AgentConversationService $agentConversations,
        private EntityManagerInterface $entityManager,
        private ScenarioResolverInterface $scenarios,
        private RequestStack $requestStack,
        private AgentToolCatalogService $toolCatalog,
        private AgentBackToolsService $backTools,
        private AgentToolNoticeService $notices,
    ) {
    }

    /** The conversation the chat opens on for a person: the one they last spoke in, or a new one. */
    public function current(UserEntityInterface $user): SyrtisConversation
    {
        return $this->conversations->findLastForUser($user, $this->scenarios->getScenario())
            ?? $this->open($user);
    }

    public function open(UserEntityInterface $user): SyrtisConversation
    {
        $conversation = new SyrtisConversation($this->scenarios->getScenario());
        $this->entityManager->persist($conversation);
        $this->conversationService->join($conversation, $user);
        $this->agentConversations->agentParticipant($conversation);
        $this->entityManager->flush();

        return $conversation;
    }

    /**
     * What the person wrote, sent to Syrtis as one turn of its session — the
     * files they sent with it, if any, kept there as the session's artifacts,
     * stamped as what they are (`voice`, `file`). What the agent answers comes
     * back on the callback, not here.
     *
     * @param list<UploadedFile> $files
     */
    public function send(ConversationMessage $message, array $files = []): void
    {
        /** @var SyrtisConversation $conversation */
        $conversation = $message->getConversation();

        // What the person wrote is part of the conversation the agent reads
        // back: stamped `history`, as the scenario expects of a turn. Where
        // they wrote it from goes with it, for this turn alone.
        $words = '' !== trim((string) $message->getBody()) ? [[
            'content' => $message->getBody(),
            'stamps' => [ToolResultMessage::STAMP_HISTORY, self::STAMP_USER_INPUT],
        ]] : [];
        [$parts, $fileStamps] = $this->fileParts($files);

        $this->sendTurn(
            $conversation,
            [...$words, ...$this->filesSaid($files, [] === $words), ...$this->currentPage($conversation)],
            $parts,
            $fileStamps,
        );
    }

    /**
     * The session lacked its context (`CONTEXT_REQUIRED`): sent again, with
     * the turn it stopped — its messages, the files it carried kept in the
     * session already. A turn that carried it already is not sent again: the
     * session asking still is a fault of the scenario, not a loop to feed.
     *
     * @throws \LogicException when the turn stopped carried the context
     */
    public function resendWithContext(SyrtisConversation $conversation): void
    {
        $turn = $conversation->getLastTurn();

        if ($turn['withContext']) {
            throw new \LogicException(sprintf('The session %s asks for its context again, the turn sent carrying it: its scenario does not read it.', $conversation->getRemoteId()));
        }

        $conversation->setContextFingerprint(null)->setPageFingerprint(null);
        $this->sendTurn($conversation, $turn['messages']);
    }

    /**
     * A turn sent to the session, the session's context with it when the
     * session may lack it — first sent, or changed since —: what the app
     * sets once (its tools, `TOOLS`), read there from the history after.
     * The turn is kept, to be sent again should the session say it lacks
     * its context.
     *
     * @param list<array<string, mixed>> $messages
     * @param array<string, mixed>       $files
     * @param array<string, list<string>> $fileStamps
     */
    private function sendTurn(SyrtisConversation $conversation, array $messages, array $files = [], array $fileStamps = []): void
    {
        $sessionId = $this->remoteId($conversation);
        $context = [$this->tools($conversation)];
        $fingerprint = hash('sha256', json_encode($context, JSON_THROW_ON_ERROR));
        $previous = $conversation->getContextFingerprint();
        $sendsContext = $fingerprint !== $previous;

        // The page shown, sent only when it is not the one sent last: the
        // scenario reads the last of the conversation.
        $pages = array_filter($messages, static fn (array $message): bool => self::MESSAGE_CURRENT_PAGE === ($message['name'] ?? null));
        $pageFingerprint = $pages ? hash('sha256', json_encode(array_values($pages), JSON_THROW_ON_ERROR)) : null;
        $previousPage = $conversation->getPageFingerprint();
        $sent = null === $pageFingerprint || $pageFingerprint !== $previousPage
            ? $messages
            : array_values(array_diff_key($messages, $pages));

        // Kept before it leaves: the session may answer — say it lacks its
        // context — before the send returns, on another request reading this
        // turn. The turn kept whole, its page with it: sent again, it is sent
        // to a session that may have none.
        $conversation->setContextFingerprint($fingerprint)->setLastTurn($messages, $sendsContext);
        $conversation->setPageFingerprint($pageFingerprint ?? $previousPage);
        $this->entityManager->flush();

        try {
            $this->remoteSessions()->sendMessage(
                sessionId: $sessionId,
                messages: [...$sent, ...($sendsContext ? $context : [])],
                files: $files,
                fileStamps: $fileStamps,
            );
        } catch (\Throwable $exception) {
            // Not sent: the context is not the session's either, nor the
            // page — sent with the next turn.
            $conversation->setContextFingerprint($previous)->setPageFingerprint($previousPage);
            $this->entityManager->flush();

            throw $exception;
        }
    }

    /**
     * The files sent, but the voice, said to the agent as a line of the
     * conversation — each by its name, its type and its size —: what it reads
     * back of them, their content aside. What the person asks, when they
     * wrote nothing (`user_input`); none when there is no such file.
     *
     * @param list<UploadedFile> $files
     *
     * @return list<array<string, mixed>>
     */
    private function filesSaid(array $files, bool $alone): array
    {
        $said = [];

        foreach ($files as $file) {
            $mimeType = $file->getClientMimeType() ?: 'application/octet-stream';

            if (! str_starts_with($mimeType, 'audio/')) {
                $said[] = sprintf('- %s (%s, %s)', $file->getClientOriginalName(), $mimeType, $this->sizeOf((int) $file->getSize()));
            }
        }

        if ([] === $said) {
            return [];
        }

        return [[
            'content' => "Attached files:\n".implode("\n", $said),
            'stamps' => $alone
                ? [ToolResultMessage::STAMP_HISTORY, self::STAMP_USER_INPUT]
                : [ToolResultMessage::STAMP_HISTORY],
        ]];
    }

    private function sizeOf(int $bytes): string
    {
        return match (true) {
            $bytes >= 1048576 => round($bytes / 1048576, 1).' MB',
            $bytes >= 1024 => round($bytes / 1024).' KB',
            default => $bytes.' B',
        };
    }

    /**
     * The files as the client sends them — each under its own field
     * (`upload_<n>`), its name and its type as the browser said them —, and
     * the stamps of each, by that field.
     *
     * @param list<UploadedFile> $files
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, list<string>>}
     */
    private function fileParts(array $files): array
    {
        $parts = [];
        $stamps = [];

        foreach (array_values($files) as $index => $file) {
            $mimeType = $file->getClientMimeType() ?: 'application/octet-stream';
            $parts[] = [
                'contents' => fopen($file->getPathname(), 'rb'),
                'filename' => $file->getClientOriginalName(),
                'headers' => ['Content-Type' => $mimeType],
            ];
            $stamps['upload_'.$index] = [str_starts_with($mimeType, 'audio/') ? self::STAMP_VOICE : self::STAMP_FILE];
        }

        return [$parts, $stamps];
    }

    /**
     * Where the person is — the page their chat is open on, the language the
     * interface is shown in —, as the scenario reads it (`CURRENT_PAGE`): the
     * labels on screen are in that language, whatever they write in. Read
     * from the request their page made: what they wrote, or what came of the
     * agent's calls — posted from the page they ran on, the one reached after
     * a navigation. With it, the frame of that page as it stands (`title`,
     * `outline`, `links`: AgentConversation::$pageOutline, sent by the page
     * with the same request), and how to read it (`usage`): the scenario
     * shows the agent the page of now, never one read before. None outside a request of their page: a back
     * tool answered on Syrtis' callback says nothing of where they are.
     *
     * @return list<array<string, mixed>>
     */
    private function currentPage(SyrtisConversation $conversation): array
    {
        $request = $this->requestStack->getCurrentRequest();

        if (null === $request) {
            return [];
        }

        $referer = (string) $request->headers->get('referer', '');
        $page = '' !== $referer ? parse_url($referer, PHP_URL_PATH) : null;

        if (! is_string($page)) {
            return [];
        }

        $frame = array_intersect_key($conversation->getPageOutline() ?? [], ['title' => true, 'outline' => true, 'links' => true]);

        return [[
            'name' => self::MESSAGE_CURRENT_PAGE,
            'contentType' => Message::CONTENT_TYPE_JSON,
            'content' => json_encode([
                'interfaceLanguage' => $request->getLocale(),
                'page' => $page,
                ...$frame,
                // How to read the frame, as the tool reading the page says it
                // (symfony-loader, AgentToolNoticeService): the scenario shows
                // it beside the frame, writing none of its own.
                ...(($usage = $this->notices->forFrame($frame)) ? ['usage' => $usage] : []),
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]];
    }

    /**
     * The tools the agent is given, as the scenario reads them (`TOOLS`):
     * the page's it acts in — the last it sent — and the server's. Part of
     * the session's context: sent when it changed (`sendTurn()`).
     *
     * @return array<string, mixed>
     */
    private function tools(SyrtisConversation $conversation): array
    {
        $owner = $this->agentConversations->holderOf($conversation)?->getUser();

        return [
            'name' => self::MESSAGE_TOOLS,
            'contentType' => Message::CONTENT_TYPE_TOOLS,
            'content' => json_encode(
                // As the person the conversation is with, whoever's request this is — theirs, or
                // Syrtis' callback —: the tools they may use are the same from one turn to the next.
                $this->backTools->runAs(
                    $owner instanceof UserInterface ? $owner : null,
                    fn (): array => $this->toolCatalog->forModel($conversation->getPageTools()),
                ),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ),
        ];
    }

    /**
     * What came of the calls the agent made together, sent to Syrtis as one
     * turn of its session: the agent goes on once, all of them read. Where
     * the person is now goes with it, as with what they write: a call may
     * have led elsewhere, and the agent goes on from the page shown.
     *
     * @param list<ConversationMessage> $results The tool lines, in the order
     *     the calls were written.
     */
    public function sendToolResults(SyrtisConversation $conversation, array $results): void
    {
        $this->sendTurn($conversation, [...array_map(
            static fn (ConversationMessage $result): array => ToolResultMessage::toSyrtis(ToolResultMessage::read($result)),
            $results,
        ), ...$this->currentPage($conversation)]);
    }

    /**
     * What the agent has under way stopped on Syrtis: its session's turns not
     * done yet cancelled. A conversation never sent has nothing to stop.
     */
    public function stop(SyrtisConversation $conversation): void
    {
        if (null === $conversation->getRemoteId()) {
            return;
        }

        $this->remoteSessions()->stopSession($conversation->getRemoteId());
    }

    private function remoteId(SyrtisConversation $conversation): string
    {
        if (null === $conversation->getRemoteId()) {
            // Named after who talks in it and when it began, to find it again among the scenario's sessions.
            $holder = $this->agentConversations->holderOf($conversation);
            $remote = $this->remoteSessions()->createSession(
                scenarioId: $conversation->getScenario(),
                title: $conversation->getTitle()
                    ?? implode(' · ', array_filter([$holder?->getLabel(), (new \DateTimeImmutable())->format('Y-m-d H:i')])),
            );

            // A new session holds no page yet: the next one is sent, whatever was sent before.
            $conversation->setRemoteId($remote->getId())->setPageFingerprint(null);
            $this->entityManager->flush();
        }

        return $conversation->getRemoteId();
    }

    private function remoteSessions(): RemoteSessionRepository
    {
        /** @var RemoteSessionRepository $repository */
        $repository = $this->client->getRepository('session');

        return $repository;
    }
}
