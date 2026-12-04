<?php
declare(strict_types=1);

namespace Cosmo\Tests\Unit\View;

use Cosmo\View\View;
use PHPUnit\Framework\TestCase;

final class ShortAuthorsTest extends TestCase
{
    public function testKeepsAuthorsWithNumberedPrefixes(): void
    {
        // Legacy byline for hep-ph/0508183.
        $authors = '(1) Bohdan Grzadkowski (Warsaw U.), (2) Zenro Hioki (U. Tokushima), '
            . '(3) Kazumasa Ohkuma (Fukui U. Tech.), (4) Jose Wudka (UC Riverside)';

        self::assertSame('Bohdan Grzadkowski, Zenro Hioki, Kazumasa Ohkuma, Jose Wudka', View::shortAuthors($authors));
    }

    public function testRemovesNumberedAffiliationTailFromLegacyByline(): void
    {
        // Legacy byline for astro-ph/0510556.
        $authors = '(Antonio Pipino (1), Francesca Matteucci (1,2), Cristina Chiappini (2), '
            . "(1) Dipartimento di Astronomia, Universita' di Trieste (2) INAF-Osservatorio Astronomico di Trieste)";

        self::assertSame('Antonio Pipino, Francesca Matteucci, Cristina Chiappini', View::shortAuthors($authors));
    }

    public function testKeepsCollaborationCreditsWhenShorteningByline(): void
    {
        $authors = 'A (for the LIGO Scientific Collaboration), B, C, D, E, F, '
            . 'G (for the LIGO Scientific Collaboration), H (for the Pierre Auger Collaboration, Analysis Group)';

        self::assertSame(
            'A (for the LIGO Scientific Collaboration), B, C, D, E, F … (+2 more) '
                . '(for the Pierre Auger Collaboration, Analysis Group)',
            View::shortAuthors($authors),
        );
    }
}
