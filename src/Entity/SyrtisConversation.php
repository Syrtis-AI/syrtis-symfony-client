<?php

namespace SyrtisSymfonyClient\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SyrtisSymfonyClient\Repository\SyrtisConversationRepository;
use Wexample\Pseudocode\Attribute\PseudocodeExport;
use Wexample\SymfonyAiConversation\Entity\AgentConversation;

/**
 * A conversation Syrtis holds: the scenario it runs on there, and the session
 * Syrtis opened for it — null until the first message is sent, which is when
 * Syrtis is asked for one. The person talking to it and the scenario's agent
 * are its participants.
 */
#[PseudocodeExport(inherited: true)]
#[ORM\Entity(repositoryClass: SyrtisConversationRepository::class)]
#[ORM\Table(name: 'syrtis_conversation')]
class SyrtisConversation extends AgentConversation
{
    /** What the agent's qualified name starts with: Syrtis runs it. */
    final public const string AGENT_PREFIX = 'syrtis:';

    /** The scenario's id on the Syrtis the session was opened on. */
    #[ORM\Column(type: Types::STRING, length: 64)]
    protected string $scenario;

    /** The session's own id on Syrtis, the one its messages come back under. */
    #[ORM\Column(type: Types::STRING, length: 64, nullable: true, unique: true)]
    protected ?string $remoteId = null;

    /**
     * The fingerprint of the session's context as last sent — what the app
     * sets in the session once, its tools —: sent again only when it changed,
     * or when the session says it lacks it (`CONTEXT_REQUIRED`).
     */
    #[ORM\Column(type: Types::STRING, length: 64, nullable: true)]
    protected ?string $contextFingerprint = null;

    /**
     * The page the agent was last shown, as sent to the session
     * (`CURRENT_PAGE`), by its fingerprint: the same page is not sent again
     * — the scenario reads the last one of the conversation.
     */
    #[ORM\Column(type: Types::STRING, length: 64, nullable: true)]
    protected ?string $pageFingerprint = null;

    /**
     * The last turn sent — its messages, its files aside — and whether the
     * context went with it: sent again, with the context, when the session
     * lacked it; never twice in a row.
     *
     * @var array{messages: list<array<string, mixed>>, withContext: bool}|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    protected ?array $lastTurn = null;

    public function __construct(string $scenario)
    {
        parent::__construct();

        $this->scenario = $scenario;
        // The agent is the scenario: what the conversation names its agent by
        // when the app holds no record of it.
        $this->setAgentName(self::AGENT_PREFIX.$scenario);
    }

    public function getScenario(): string
    {
        return $this->scenario;
    }

    public function getRemoteId(): ?string
    {
        return $this->remoteId;
    }

    public function setRemoteId(?string $remoteId): static
    {
        $this->remoteId = $remoteId;

        return $this;
    }

    public function getContextFingerprint(): ?string
    {
        return $this->contextFingerprint;
    }

    public function setContextFingerprint(?string $contextFingerprint): static
    {
        $this->contextFingerprint = $contextFingerprint;

        return $this;
    }

    public function getPageFingerprint(): ?string
    {
        return $this->pageFingerprint;
    }

    public function setPageFingerprint(?string $pageFingerprint): static
    {
        $this->pageFingerprint = $pageFingerprint;

        return $this;
    }

    /** @return array{messages: list<array<string, mixed>>, withContext: bool} */
    public function getLastTurn(): array
    {
        return $this->lastTurn ?? ['messages' => [], 'withContext' => false];
    }

    /** @param list<array<string, mixed>> $messages */
    public function setLastTurn(array $messages, bool $withContext): static
    {
        $this->lastTurn = ['messages' => $messages, 'withContext' => $withContext];

        return $this;
    }
}
