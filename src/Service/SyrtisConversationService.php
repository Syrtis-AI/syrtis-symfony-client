<?php

namespace SyrtisSymfonyClient\Service;

use Doctrine\ORM\EntityManagerInterface;
use SyrtisClient\Common\SyrtisClient;
use SyrtisClient\Repository\SessionRepository as RemoteSessionRepository;
use SyrtisSymfonyClient\Entity\SyrtisConversation;
use SyrtisSymfonyClient\Interface\ScenarioResolverInterface;
use SyrtisSymfonyClient\Repository\SyrtisConversationRepository;
use Wexample\SymfonyAiConversation\Service\AgentConversationService;
use Wexample\SymfonyConversation\Entity\ConversationMessage;
use Wexample\SymfonyConversation\Service\ConversationService;
use Wexample\SymfonyHelpers\Entity\Interfaces\UserEntityInterface;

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
    public function __construct(
        private SyrtisClient $client,
        private SyrtisConversationRepository $conversations,
        private ConversationService $conversationService,
        private AgentConversationService $agentConversations,
        private EntityManagerInterface $entityManager,
        private ScenarioResolverInterface $scenarios,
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
     * What the person wrote, sent to Syrtis as one turn of its session. What
     * the agent answers comes back on the callback, not here.
     */
    public function send(ConversationMessage $message): void
    {
        /** @var SyrtisConversation $conversation */
        $conversation = $message->getConversation();

        // What the person wrote is part of the conversation the agent reads
        // back: stamped `history`, as the scenario expects of a turn.
        $this->remoteSessions()->sendMessage(
            sessionSecureId: $this->remoteId($conversation),
            messages: [[
                'content' => $message->getBody(),
                'stamps' => [ToolResultMessage::STAMP_HISTORY],
            ]],
        );
    }

    /**
     * What came of the calls the agent made together, sent to Syrtis as one
     * turn of its session: the agent goes on once, all of them read.
     *
     * @param list<ConversationMessage> $results The tool lines, in the order
     *     the calls were written.
     */
    public function sendToolResults(SyrtisConversation $conversation, array $results): void
    {
        $this->remoteSessions()->sendMessage(
            sessionSecureId: $this->remoteId($conversation),
            messages: array_map(
                static fn (ConversationMessage $result): array => ToolResultMessage::toSyrtis(ToolResultMessage::read($result)),
                $results,
            ),
        );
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
            $remote = $this->remoteSessions()->createSession(
                scenarioSecureId: $conversation->getScenario(),
                title: $conversation->getTitle(),
            );

            $conversation->setRemoteId($remote->getId());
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
