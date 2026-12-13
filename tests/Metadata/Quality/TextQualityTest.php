<?php

declare(strict_types=1);

namespace App\Tests\Metadata\Quality;

use App\Metadata\Quality\LanguageDetector;
use App\Metadata\Quality\SummaryInspector;
use App\Metadata\Quality\SummaryIssue;
use App\Metadata\Quality\TextCleaner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TextQualityTest extends TestCase
{
    private const string FRENCH = 'Dans la Conurb, la plus grande métropole du monde, Henry Dorsett Case est un hacker. Il est le meilleur et rien ne lui résiste, mais un jour il vole ses employeurs et ceux-ci le privent de son talent pour toujours.';

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cleanings(): iterable
    {
        yield 'publisher html' => ['<div><p style="font-size: 14px">Comment concilier l&rsquo;écriture et la maternité ?</p><p>Un roman.</p></div>', "Comment concilier l’écriture et la maternité ?\nUn roman."];
        yield 'chat preamble and bold' => ['Bien sûr ! Voici un résumé factuel du livre **"T01"** de Bartosz Sztybor :  Dans un univers **dystopique**, Giannis survit.', 'Dans un univers dystopique, Giannis survit.'];
        yield 'english preamble' => ["Here is a summary of the book:\n\nA detective arrives in town.", 'A detective arrives in town.'];
        yield 'italics' => ['*Genius* de Marc Bernardin est une bande dessinée.', 'Genius de Marc Bernardin est une bande dessinée.'];
        yield 'bullet list' => ["- **Zoo** est un thriller.\n- Le héros est un biologiste.", "Zoo est un thriller.\nLe héros est un biologiste."];
        yield 'label' => ['Présentation de l\'éditeur : Dis-moi qui tu aimes.', 'Dis-moi qui tu aimes.'];
        yield 'closing remark' => ["Un roman d'aventure.\n\nN'hésitez pas si vous souhaitez plus de détails !", "Un roman d'aventure."];
        // Must not be touched
        yield 'year at the start' => ['1949. Kathy Austin est envoyée par le MI6 en Amazonie.', '1949. Kathy Austin est envoyée par le MI6 en Amazonie.'];
        yield 'dialogue dash' => ["- Bonjour, dit-il.\nElle ne répondit pas.", "- Bonjour, dit-il.\nElle ne répondit pas."];
        yield 'multiplication' => ['Il compte 3 * 4 * 5 pommes.', 'Il compte 3 * 4 * 5 pommes.'];
    }

    #[DataProvider('cleanings')]
    public function testClean(string $input, string $expected): void
    {
        self::assertSame($expected, TextCleaner::clean($input));
    }

    public function testLanguageDetection(): void
    {
        self::assertSame('fr', LanguageDetector::detect(self::FRENCH));
        self::assertSame('en', LanguageDetector::detect('Just after devastating riots tear through Los Angeles in 1965, the police turn up on the doorstep of Easy Rawlins and they want his help with a case.'));
        self::assertNull(LanguageDetector::detect('Trop court.'));

        self::assertSame('fr', LanguageDetector::normalize('fr_FR'));
        self::assertSame('fr', LanguageDetector::normalize('fre'));
        self::assertSame('en', LanguageDetector::normalize('English'));
        self::assertNull(LanguageDetector::normalize(''));
    }

    public function testInspect(): void
    {
        self::assertSame([], SummaryInspector::inspect(self::FRENCH, 'fr'));
        self::assertSame([SummaryIssue::Empty], SummaryInspector::inspect('  '));
        self::assertContains(SummaryIssue::WrongLanguage, SummaryInspector::inspect(self::FRENCH, 'en'));
        self::assertContains(SummaryIssue::Html, SummaryInspector::inspect('<p>'.self::FRENCH.'</p>'));
        self::assertContains(SummaryIssue::Preamble, SummaryInspector::inspect('Voici un résumé :'."\n".self::FRENCH));
    }

    /**
     * @return iterable<int, array{string, bool}>
     */
    public static function refusals(): iterable
    {
        yield ['I\'m sorry, but "Niente di nuovo" is not a book by Zerocalcare. Zerocalcare is an Italian cartoonist known for his graphic novels and his comics about Rome.', true];
        yield ['Il semble que there is no book titled "Home Sweet Home" by Siya Oum in the series. However, here is a summary of the final issue of the first volume.', true];
        yield ['Je n\'ai pas trouvé d\'informations sur ce livre, mais il s\'agit probablement d\'un roman policier se déroulant à Paris dans les années cinquante.', true];
        // Narrative that looks like a refusal
        yield ['Le premier tome de la série "Il semble que Sa Majesté soit en colère" présente l\'histoire d\'une jeune fille nommée Myne qui vit au palais royal.', false];
        yield ['Sur une lande désolée, le château dangereux se dresse, verrou stratégique où s\'affrontent anglais et écossais depuis des générations.', false];
    }

    #[DataProvider('refusals')]
    public function testRefusals(string $summary, bool $isRefusal): void
    {
        self::assertSame($isRefusal, in_array(SummaryIssue::Refusal, SummaryInspector::inspect($summary), true));
    }
}
