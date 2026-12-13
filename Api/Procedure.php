<?php
namespace Kanboard\Plugin\Recall\Api;

use JsonRPC\Exception\AccessDeniedException;
use Pimple\Container;

final class Procedure
{
    public function __construct(private Container $container) {}

    /** The caller's own due cards in review order, 50 per page; never anyone else's. */
    public function getMyDueCards(mixed $offset = 0, mixed $deck = null): array
    {
        $cards = $this->container['recallCards'];
        // A deck that trims to nothing is no filter, as on the review page.
        $deck = is_string($deck) && trim($deck) === '' ? null : $deck;
        if ($this->container['api']->getUsername() === 'jsonrpc' || !$cards->owner()
            || !is_int($offset) || $offset < 0 || ($deck !== null && (!is_string($deck) || !$cards->validDeck($deck)))) {
            throw new AccessDeniedException();
        }
        return array_map(static fn (array $card) => [
            'id'=>$card['id'], 'deck'=>$card['deck'], 'front'=>$card['front'], 'back'=>$card['back'],
            'due_day'=>$card['due_day'], 'interval_days'=>$card['interval_days'], 'task'=>$card['task'],
        ], $cards->queue($deck === null ? null : trim($deck), $offset));
    }
}
