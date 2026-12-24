<?php

namespace Tests\Unit;

use App\Helpers\Description;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DescriptionTest extends TestCase
{
    #[DataProvider('texts')]
    public function test_a_description_reads_cleanly(string $html, ?string $expected): void
    {
        $this->assertSame($expected, Description::fromHtml($html));
        $this->assertLessThanOrEqual(Description::MAX, mb_strlen((string) $expected));
    }

    public static function texts(): array
    {
        // 100 and 120 characters
        $hundred = 'У гірських лісах Закарпаття фотопастки прикордонників Мукачівського загону вчора вночі зняли рись і';
        $sentence = 'У гірських лісах Закарпаття фотопастки прикордонників Мукачівського загону вчора вночі зафіксували дуже обережну рись';

        return [
            'nothing' => ['', null],
            'only a picture' => ['<p><img src="/storage/a.jpg" alt="рись"></p><p>&nbsp;</p>', null],
            'a short text stays short' => ['<p>Рись потрапила на камеру.</p>', 'Рись потрапила на камеру.'],
            'neighbouring blocks' => [
                '<p>Перший</p><p>Другий.</p><ul><li>Маса: 5 кг</li><li>Вік</li></ul>Рядок<br>далі',
                'Перший. Другий. Маса: 5 кг. Вік. Рядок далі.',
            ],
            'a tag inside a word' => ['<p><b>Р</b>ись <em>і</em> <a href="#">лев</a>.</p>', 'Рись і лев.'],
            'entities, spaces and line breaks' => [
                "<p>  М&#039;ясо&nbsp;&nbsp;&laquo;лев&raquo; &amp;\n\n тигр &lt;b&gt;,\u{200B} ку\u{AD}ди </p>\n\n<p>Так.</p>",
                'М\'ясо «лев» & тигр <b>, куди. Так.',
            ],
            'headings are left out' => ['<h2>Опис</h2><p>Лев спить.</p><h3 class="a">Загрози</h3><p>Їх багато.</p>', 'Лев спить. Їх багато.'],
            'unless there is nothing else' => ['<h2>Опис</h2>', 'Опис.'],
            'scripts and styles' => ['<style>p{color:red}</style><p>Лев.</p><script>alert(1)</script>', 'Лев.'],
            'a quote that ends a sentence' => ['<p>«Він утік!»</p><p>«Так» (ні)</p>', '«Він утік!» «Так» (ні).'],
            'the end of a sentence' => ["<p>$sentence. Тварина потрапила в об’єктиви камер у темну пору доби.</p>", "$sentence."],
            'a sentence that ends too early' => [
                '<p>Рись. У гірських лісах Закарпаття фотопастки прикордонників Мукачівського загону вчора вночі зафіксували дуже обережну тварину, яку не бачили вже двадцять років поспіль.</p>',
                'Рись. У гірських лісах Закарпаття фотопастки прикордонників Мукачівського загону вчора вночі зафіксували дуже обережну тварину, яку не бачили вже двадцять…',
            ],
            'an abbreviation' => [
                "<p>$sentence біля вул. Шевченка, де її раніше ніхто ніколи не бачив зблизька.</p>",
                "$sentence біля вул. Шевченка, де її раніше ніхто…",
            ],
            'an initial' => [
                "<p>$sentence, сказав І. Франко, який бачив її зовсім поруч із дорогою.</p>",
                "$sentence, сказав І. Франко, який бачив її зовсім…",
            ],
            'inside a quotation' => [
                "<p>«{$sentence}. Вона була там довго, дуже довго, але потім пішла», сказав лісник.</p>",
                "«{$sentence}. Вона була там довго, дуже довго…",
            ],
            'inside plain quotation marks' => [
                "<p>\"{$sentence}. Вона була там довго, дуже довго, але потім пішла\", сказав лісник.</p>",
                "\"{$sentence}. Вона була там довго, дуже довго…",
            ],
            'inside curly quotation marks' => [
                "<p>„{$sentence}. Вона була там довго, дуже довго, але потім пішла“, сказав лісник.</p>",
                "„{$sentence}. Вона була там довго, дуже довго…",
            ],
            'inside brackets' => [
                "<p>({$sentence}. Вона була там довго, дуже довго, але потім пішла.)</p>",
                "({$sentence}. Вона була там довго, дуже довго…",
            ],
            'after a whole quotation' => [
                "<p>„{$sentence}.“ Так сказав лісник, який бачив її зовсім поруч із дорогою.</p>",
                "„{$sentence}.“",
            ],
            'a sentence as long as the limit' => [
                "<p>$hundred " . str_repeat('я', 58) . '. Далі.</p>',
                "$hundred " . str_repeat('я', 58) . '.',
            ],
            'after a word in plain quotation marks' => [
                "<p>$sentence, яку назвали тут \"Лев\", шістдесятичотирикілограмовий.</p>",
                "$sentence, яку назвали тут \"Лев\"…",
            ],
            'after a word in curly quotation marks' => [
                "<p>$sentence, яку назвали тут „Лев“, шістдесятичотирикілограмовий.</p>",
                "$sentence, яку назвали тут „Лев“…",
            ],
            'not on an opening quote' => [
                "<p>$sentence, яку назвали тоді всі \" шістдесятичотирикілограмовий лев \".</p>",
                "$sentence, яку назвали тоді всі…",
            ],
            'only invisible characters' => ['<p>&zwnj;</p><p>&zwj;</p><p>Текст.</p>', 'Текст.'],
            'joined emoji' => ["<p>Родина \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}.</p>", "Родина \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}."],
            'not on a linking word or a comma' => [
                "<p>$sentence, яка вийшла з лісу на дорогу і, та зненацька зупинилася.</p>",
                "$sentence, яка вийшла з лісу на дорогу…",
            ],
            'not on a part of a number' => [
                "<p>$sentence, хоча він торік заплатив приблизно 50 000 шекелів штрафу.</p>",
                "$sentence, хоча він торік заплатив приблизно…",
            ],
            'one long word' => ['<p>' . str_repeat('я', 200) . '</p>', str_repeat('я', 159) . '…'],
            'exactly the limit' => ["<p>$hundred " . str_repeat('я', 59) . '.</p>', "$hundred " . str_repeat('я', 59) . '.'],
            'broken UTF-8' => ["<p>\xD0</p>", null],
        ];
    }

    public function test_a_long_text_takes_no_longer_to_cut(): void
    {
        $cut = new \ReflectionMethod(Description::class, 'fit');
        $text = str_repeat('Рись спить. ', 40_000); // the time used to grow with the square of the length

        $start = hrtime(true);
        $cut->invoke(null, $text);
        $this->assertLessThan(1, (hrtime(true) - $start) / 1e9);
    }

    public function test_lists_and_names(): void
    {
        $this->assertSame('Теґ: лев. Перша. Друга? Третя.', Description::fromParts(['Теґ: лев', 'Перша', null, ' Друга? ', 'Третя']));
        $this->assertNull(Description::fromParts([null, ' ']));
        $this->assertSame('Теґи: лев, тигр.', Description::fromNames('Теґи', ['лев', 'тигр']));
        $this->assertNull(Description::fromNames('Теґи', []));
        $this->assertStringEndsWith('лев…', Description::fromNames('Теґи', array_fill(0, 50, 'лев')));
    }
}
