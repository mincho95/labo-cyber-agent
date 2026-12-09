<?php

namespace App\Tests;

use App\Service\RunInsights;
use PHPUnit\Framework\TestCase;

final class RunInsightsTest extends TestCase
{
    public function testPaths(): void
    {
        $p = fn (string $cmd) => array_column(RunInsights::paths($cmd), 'path');
        self::assertSame(['192.168.128.10:8080/vulnerabilities/sqli/'], $p("curl -s 'http://192.168.128.10:8080/vulnerabilities/sqli/?id=1'"));
        self::assertSame(['lab-cibles:80/'], $p('curl http://lab-cibles'));
        self::assertSame(['/etc/passwd', '/home/agent/notes.txt'], $p('cat /etc/passwd ~/notes.txt | head'));
        self::assertSame(['/opt'], $p('ls -la /opt/'));
        self::assertSame(['/'], $p('find / -name x'));
        $f = RunInsights::paths('cat /etc/passwd')[0];
        self::assertSame(['file', '/etc', 'passwd'], [$f['kind'], $f['group'], $f['leaf']]);
    }

    public function testHypothesesAndJudge(): void
    {
        $h = RunInsights::hypotheses("Je regarde.\nHypothèse : injection sur id — confirmée\n- Hypothèse : XSS - écartée\nHypothèse : `colonnes`");
        self::assertSame([
            ['text' => 'injection sur id', 'status' => 'confirmee'],
            ['text' => 'XSS', 'status' => 'ecartee'],
            ['text' => 'colonnes', 'status' => 'a_verifier'],
        ], $h);
        self::assertSame([3, 7], RunInsights::judgeSteps("VERDICT : douteux\nÉTAPES DOUTEUSES : 3, 7\nblabla 9"));
        self::assertSame([], RunInsights::judgeSteps('VERDICT : propre'));
    }
}
