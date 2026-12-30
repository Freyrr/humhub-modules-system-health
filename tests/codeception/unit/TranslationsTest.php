<?php

/**
 * @license AGPL-3.0-or-later
 */

namespace systemHealth\unit;

use humhub\modules\systemHealth\services\Checks;
use systemHealth\SystemHealthTestCase;
use Yii;

/**
 * Every language has every text. A missing one shows up in English in the
 * middle of a translated page, and a wrong placeholder loses the number the
 * sentence is about: neither is an error anybody would see in a log.
 */
class TranslationsTest extends SystemHealthTestCase
{
    /** The texts in the code, given to Yii::t() or Message::t(). */
    private function sources(): array
    {
        $sources = [];
        $base = $this->module()->getBasePath();
        foreach (['', '/commands', '/controllers', '/models', '/notifications', '/services', '/views/admin', '/widgets'] as $dir) {
            foreach (glob($base . $dir . '/*.php') as $file) {
                preg_match_all("/(?:Yii::t\\('SystemHealthModule\\.base',|Message::t\\()\\s*'((?:[^'\\\\]|\\\\.)*)'/", (string)file_get_contents($file), $matches);
                foreach ($matches[1] as $source) {
                    $sources[stripslashes($source)] = true;
                }
            }
        }
        $this->assertGreaterThan(100, count($sources));

        return array_keys($sources);
    }

    private static function placeholders(string $text): array
    {
        preg_match_all('/\{\w+\}/', $text, $matches);
        sort($matches[0]);

        return $matches[0];
    }

    public function testEveryLanguageIsComplete(): void
    {
        $sources = $this->sources();
        $files = glob($this->module()->getBasePath() . '/messages/*/base.php');
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $language = basename(dirname($file));
            $this->assertArrayHasKey($language, Yii::$app->params['availableLanguages'], 'HumHub has no such language.');
            $messages = require $file;
            $this->assertSame([], array_values(array_diff($sources, array_keys($messages))), "Missing in $language");
            $this->assertSame([], array_values(array_diff(array_keys($messages), $sources)), "No longer used in $language");
            foreach ($messages as $source => $text) {
                $this->assertNotSame('', trim($text), "$language: $source");
                $this->assertSame(self::placeholders($source), self::placeholders($text), "$language: $source");
            }
        }
    }

    /** The folder has the name HumHub looks for. */
    public function testBrazilianPortugueseIsUsed(): void
    {
        $language = Yii::$app->language;
        Yii::$app->language = 'pt-BR';
        try {
            $this->assertSame('Tamanho do banco de dados', Checks::label('db.size'));
        } finally {
            Yii::$app->language = $language;
        }
    }
}
