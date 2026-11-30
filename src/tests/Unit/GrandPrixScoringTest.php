<?php

namespace Tests\Unit;

use App\Models\GrandPrixRoundPlayer;
use PHPUnit\Framework\TestCase;

class GrandPrixScoringTest extends TestCase
{
    public function test_unsolved_always_returns_zero(): void
    {
        $score = GrandPrixRoundPlayer::calculateScore(
            solved: false,
            guessesUsed: 1,
            maxGuesses: 15,
            secondsTaken: 10,
            timeLimit: 120,
        );

        $this->assertSame(0, $score);
    }

    public function test_instant_first_guess_awards_maximum_score(): void
    {
        $score = GrandPrixRoundPlayer::calculateScore(
            solved: true,
            guessesUsed: 1,
            maxGuesses: 15,
            secondsTaken: 0,
            timeLimit: 120,
        );

        // base (100) + guessBonus ((15 - 1) * 5 = 70) + timeBonus (50)
        $this->assertSame(220, $score);
    }

    public function test_partial_guess_and_time_bonuses_are_calculated_correctly(): void
    {
        $score = GrandPrixRoundPlayer::calculateScore(
            solved: true,
            guessesUsed: 5,
            maxGuesses: 15,
            secondsTaken: 60,
            timeLimit: 120,
        );

        // base (100) + guessBonus (10 * 5 = 50) + timeBonus (0.5 * 50 = 25)
        $this->assertSame(175, $score);
    }

    public function test_bonuses_never_go_negative_at_limits(): void
    {
        $score = GrandPrixRoundPlayer::calculateScore(
            solved: true,
            guessesUsed: 15,
            maxGuesses: 15,
            secondsTaken: 120,
            timeLimit: 120,
        );

        // base (100) + guessBonus (0) + timeBonus (0)
        $this->assertSame(100, $score);
    }
}
