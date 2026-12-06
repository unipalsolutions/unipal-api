<?php

namespace Modules\Crm\Enums;

/** Pipeline stages and default win probabilities, from the BD pipeline sheet (Config tab). */
enum LeadStage: string
{
    case New = 'new';
    case Contacted = 'contacted';
    case MeetingScheduled = 'meeting_scheduled';
    case MeetingHeld = 'meeting_held';
    case ProposalSent = 'proposal_sent';
    case Negotiation = 'negotiation';
    case VerbalCommit = 'verbal_commit';
    case Won = 'won';
    case Lost = 'lost';
    case Paused = 'paused';
    /** Stopped answering after several follow-ups. */
    case Ghosted = 'ghosted';
    /** Removed from the pipeline: duplicate, spam or not a real prospect. */
    case Excluded = 'excluded';

    public function defaultProbability(): int
    {
        return match ($this) {
            self::New => 10,
            self::Contacted => 20,
            self::MeetingScheduled => 30,
            self::MeetingHeld => 40,
            self::ProposalSent => 50,
            self::Negotiation => 65,
            self::VerbalCommit => 85,
            self::Won => 100,
            self::Lost, self::Paused, self::Ghosted, self::Excluded => 0,
        };
    }

    public function isClosed(): bool
    {
        return in_array($this, [self::Won, self::Lost, self::Excluded], true);
    }

    /** Still being worked, as the sheet's "Open / Active Leads": not won, lost, paused, ghosted or excluded. */
    public function isOpen(): bool
    {
        return ! $this->isClosed() && ! in_array($this, [self::Paused, self::Ghosted], true);
    }

    /** @return list<string> */
    public static function openValues(): array
    {
        return array_values(array_map(fn (self $s) => $s->value, array_filter(self::cases(), fn (self $s) => $s->isOpen())));
    }
}
