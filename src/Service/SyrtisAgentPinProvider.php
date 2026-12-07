<?php

namespace SyrtisSymfonyClient\Service;

use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use SyrtisSymfonyClient\Interface\ScenarioResolverInterface;
use SyrtisSymfonyClient\Repository\SyrtisConversationRepository;
use Wexample\SymfonyAiConversation\Service\AgentConversationService;
use Wexample\SymfonyConversation\Repository\MessageRepository;
use Wexample\SymfonyConversation\Repository\UserParticipantRepository;
use Wexample\SymfonyConversation\Service\ConversationChatPropsService;
use SyrtisSymfonyClient\Entity\SyrtisConversation;
use Wexample\SymfonyConversation\Entity\Conversation;
use Wexample\SymfonyConversationDs\Interface\ConversationPinProviderInterface;
use Wexample\SymfonyConversationDs\Interface\ConversationStarterProviderInterface;
use Wexample\SymfonyHelpers\Entity\Interfaces\UserEntityInterface;

/**
 * The conversations with the Syrtis agent, the first of the person's tabs —
 * one each, the one that last spoke first —: its face and name as the
 * application gives them, what is left unread of each, and the agent's chat;
 * none yet, one tab, the conversation opened the first time it is. On the
 * screen starting one, the agent offered: a new conversation, its own Syrtis
 * session.
 */
final readonly class SyrtisAgentPinProvider implements ConversationPinProviderInterface, ConversationStarterProviderInterface
{
    /** The tab of a person who never talked with the agent: the conversation opened as it is. */
    public const string KEY = 'agent';

    /** What starts a new conversation with the agent. */
    public const string STARTER_KEY = 'syrtis-agent';

    public function __construct(
        private SyrtisConversationRepository $conversations,
        private SyrtisConversationService $syrtisConversations,
        private ScenarioResolverInterface $scenarios,
        private UserParticipantRepository $participants,
        private MessageRepository $messages,
        private ConversationChatPropsService $chatProps,
        private SyrtisAgentIdentityProvider $identity,
        private AuthorizationCheckerInterface $authorization,
    ) {
    }

    public function getPinnedConversations(UserEntityInterface $user): array
    {
        $conversations = $this->conversations->findAllForUser($user, $this->scenarios->getScenario());

        if ([] === $conversations) {
            return [$this->tab(self::KEY, null, $user)];
        }

        return array_map(fn (SyrtisConversation $conversation): array => $this->tab((string) $conversation->getId(), $conversation, $user), $conversations);
    }

    public function getStarters(UserEntityInterface $user): array
    {
        $face = $this->identity->identity();

        return [[
            'key' => self::STARTER_KEY,
            'label' => $face['label'],
            'avatar' => $face,
        ]];
    }

    public function start(string $key, UserEntityInterface $user): ?Conversation
    {
        return self::STARTER_KEY === $key ? $this->syrtisConversations->open($user) : null;
    }

    /**
     * A conversation's tab — none yet, opened when the tab is —: named by its
     * title, else the agent's name and when it last spoke, to tell them apart.
     *
     * @return array{key: string, label: string, avatar: array, unread: int, chat: callable(): array}
     */
    private function tab(string $key, ?SyrtisConversation $conversation, UserEntityInterface $user): array
    {
        $me = $conversation ? $this->participants->findOneByConversationAndUser($conversation, $user) : null;
        $face = $this->identity->identity();
        $when = $conversation?->getDateLastMessage();

        return [
            'key' => $key,
            'label' => $conversation?->getTitle() ?: $face['label'].($when ? ' · '.$when->format('d/m H:i') : ''),
            'avatar' => $face,
            'unread' => $me ? $this->messages->countUnreadFor($me) : 0,
            'chat' => fn () => [
                'component' => AgentConversationService::CHAT_COMPONENT,
                'props' => $this->chatProps->props($conversation ?? $this->syrtisConversations->open($user), $user) + [
                    // Which tools the agent ran, and with what, unfolded from
                    // the line counting its calls: the administrators', who
                    // see the agent work.
                    'toolCallDetails' => $this->authorization->isGranted('ROLE_ADMIN'),
                ],
            ],
        ];
    }
}
