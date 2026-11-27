<?php

namespace SyrtisSymfonyClient\EventListener;

use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use SyrtisSymfonyClient\Entity\SyrtisConversation;
use SyrtisSymfonyClient\Service\SyrtisConversationService;
use Wexample\PhpApi\Exceptions\ApiException;
use Wexample\SymfonyAiConversation\Event\AgentStoppedEvent;

/**
 * The person stopped the agent of a Syrtis conversation: its session's
 * turns under way cancelled on Syrtis, no step of them more. The page has
 * already stopped running its calls; Syrtis refusing is logged, the stop
 * holding on the page.
 */
#[AsEventListener]
final readonly class AgentStoppedListener
{
    public function __construct(
        private SyrtisConversationService $conversation,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(AgentStoppedEvent $event): void
    {
        if (! $event->conversation instanceof SyrtisConversation) {
            return;
        }

        try {
            $this->conversation->stop($event->conversation);
        } catch (ApiException $exception) {
            $this->logger->error('Syrtis did not stop the conversation '.$event->conversation->getId().': '.$exception->getMessage());
        }
    }
}
