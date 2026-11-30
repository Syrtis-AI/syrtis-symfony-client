<?php

namespace SyrtisSymfonyClient\EventListener;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use SyrtisSymfonyClient\Entity\SyrtisConversation;
use SyrtisSymfonyClient\Service\SyrtisConversationService;
use Wexample\PhpApi\Exceptions\ApiException;
use Wexample\SymfonyAiConversation\Event\AgentToolTurnAnsweredEvent;
use Wexample\SymfonyConversation\Entity\ConversationMessage;
use Wexample\SymfonyConversation\Repository\MessageRepository;

/**
 * The calls the agent of a Syrtis conversation made together are all
 * answered: what came of them goes to Syrtis as one turn of its session, the
 * agent going on once. Sent one by one, each would start it again — as many
 * agents as calls.
 *
 * Syrtis refusing the turn is said in the conversation, as an error line.
 */
#[AsEventListener]
final readonly class ToolTurnAnsweredListener
{
    public function __construct(
        private SyrtisConversationService $conversation,
        private MessageRepository $messages,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(AgentToolTurnAnsweredEvent $event): void
    {
        if (! $event->conversation instanceof SyrtisConversation) {
            return;
        }

        try {
            $this->conversation->sendToolResults($event->conversation, $event->results);
        } catch (ApiException $exception) {
            $this->logger->error('Syrtis refused the tool results of the conversation '.$event->conversation->getId().': '.$exception->getMessage());
            $this->messages->saveNewMessageAndPushEvent(
                conversation: $event->conversation,
                type: ConversationMessage::TYPE_ERROR,
                body: 'Syrtis could not take these tool results: '.$exception->getMessage(),
            );
        }
    }
}
