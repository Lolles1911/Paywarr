<?php

// Event cards, a planned effect and votes (Paywarr Seasons 1.7) in a real Paymenter.
//   IT_STEP=setup   a card (shop and dashboard), a planned New Year effect on the front page, an open vote and a closed one with votes
//   IT_STEP=vote    customer IT_USER votes IT_OPTION in IT_VOTE (at IT_AT, to line up parallel votes); prints the result
//   IT_STEP=counts  the votes in IT_VOTE per answer
//   IT_STEP=news    a news item for "What's new" (Paywarr), published now
use App\Models\User;
use Paymenter\Extensions\Others\PaywarrSeasons\Events;
use Paymenter\Extensions\Others\PaywarrSeasons\EventStore;

$now = time();
switch (getenv('IT_STEP')) {
    case 'setup':
        $card = Events::clean('card', ['title' => 'Halloween <on the server>', 'text' => 'Scary films all week.', 'emoji' => '🎃', 'button' => 'Join us',
            'link' => '/dashboard', 'where' => 'both', 'starts' => $now - 3600, 'ends' => $now + 86400]);
        $old = Events::clean('card', ['title' => 'An old card', 'where' => 'both', 'starts' => $now - 86400 * 3, 'ends' => $now + 86400 * 2]);
        $effect = Events::clean('effect', ['name' => 'Our birthday', 'effect' => 'newyear', 'pages' => 'home', 'starts' => $now - 3600, 'ends' => $now + 86400]);
        $vote = Events::clean('vote', ['question' => 'Which costume should the waffle wear?', 'options' => ['Hat', 'Scarf', 'Antlers'], 'subscribers' => true,
            'starts' => $now - 3600, 'ends' => $now + 86400]);
        foreach (['card' => $card, 'card2' => $old, 'effect' => $effect, 'vote' => $vote] as $kind => $item) {
            if ($item === null) {
                exit("not valid: $kind\n");
            }
            EventStore::put($kind === 'card2' ? 'card' : $kind, $item);
        }
        echo json_encode(['card' => $card['id'], 'vote' => $vote['id']]), "\n";
        break;
    case 'vote':
        $at = (int) getenv('IT_AT');
        while ($at > 0 && microtime(true) < $at) {
            usleep(20000);
        }
        echo EventStore::vote(User::findOrFail((int) getenv('IT_USER')), (string) getenv('IT_VOTE'), (int) getenv('IT_OPTION'), time()), "\n";
        break;
    case 'counts':
        $counts = EventStore::counts((string) getenv('IT_VOTE'));
        ksort($counts);
        echo json_encode($counts), "\n";
        break;
    case 'news':
        $item = \Paymenter\Extensions\Servers\Wizarr\Wizarr::saveNews(['title' => 'New guide <for Apple TV>', 'text' => 'How to watch on Apple TV.', 'link' => '/paywarr/help', 'published' => $now]);
        echo $item['id'], "\n";
        break;
}
