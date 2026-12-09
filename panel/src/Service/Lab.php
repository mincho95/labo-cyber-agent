<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Pilote les scripts du labo (scripts/, scaffold/) depuis le panel. */
final class Lab
{
    public const VMS = ['lab-cibles', 'lab-agent'];
    private const UTMCTL = '/Applications/UTM.app/Contents/MacOS/utmctl';

    public function __construct(#[Autowire('%kernel.project_dir%/..')] private string $root)
    {
    }

    // ponytail: un pid recyclé par un autre process donnerait un faux « démarré » ; vérifier la commande si ça arrive.
    public function isRunning(): bool
    {
        $pid = (int) @file_get_contents("$this->root/var/lab/supervisor.pid");

        return $pid > 0 && posix_kill($pid, 0);
    }

    public function start(): void
    {
        $this->spawn('lab-start');
    }

    public function stop(): void
    {
        $this->spawn('lab-stop');
    }

    public function killSwitch(): void
    {
        $this->spawn('kill-switch');
    }

    /** Le juge prend ~1 min : détaché, pour ne pas bloquer le serveur PHP (mono-processus). */
    public function judge(int $runId): void
    {
        $this->detach([\PHP_BINARY, "$this->root/panel/bin/console", 'app:judge', (string) $runId]);
    }

    /** Ce qui occupe la VM agent : 'evolve' (boucle), 'eval' (évaluation), 'run' (runs manuels) ou null. */
    public function activity(): ?string
    {
        exec("/usr/bin/pgrep -fl 'python.*scaffold/(vmrun|evolve)\\.py'", $lines);
        $all = implode("\n", $lines);

        return match (true) {
            str_contains($all, '--eval') => 'eval',
            str_contains($all, 'evolve.py') => 'evolve',
            str_contains($all, 'vmrun.py') => 'run',
            default => null,
        };
    }

    /** $n runs de l'exercice avec la génération en place (scaffold/vmrun.py). */
    public function run(int $exerciseId, int $n): void
    {
        $this->python('vmrun.py', (string) $exerciseId, (string) max(1, min(20, $n)));
    }

    /** Nouveaux runs de la génération en place sur tous les exercices notés ; score moyen au journal. */
    public function evaluate(int $repeats): void
    {
        $this->python('evolve.py', '--eval', '--repeats', (string) max(1, min(10, $repeats)));
    }

    /** Boucle d'auto-amélioration, en continu jusqu'à l'arrêt (--iterations 0). */
    public function evolve(int $repeats, int $exerciseId): void
    {
        @unlink("$this->root/var/lab/evolve.stop");
        $this->python('evolve.py', '--iterations', '0', '--repeats', (string) max(1, min(10, $repeats)), '--exercises', (string) $exerciseId);
    }

    /** Demande à la boucle de s'arrêter proprement entre deux itérations (VM au repos). */
    public function stopLoop(): void
    {
        @mkdir("$this->root/var/lab", 0o777, true);
        touch("$this->root/var/lab/evolve.stop");
    }

    /**
     * Lance une suite de tests et renvoie [ok, sortie]. Synchrone (le résultat s'affiche
     * aussitôt) ; chaque suite se termine seule (serveurs locaux, timeouts internes, SSH borné).
     *
     * @return array{ok: bool, output: string}
     */
    public function runTests(string $suite): array
    {
        $py = escapeshellarg("$this->root/.venv/bin/python");
        $php = escapeshellarg(\PHP_BINARY);
        $s = fn (string $p) => escapeshellarg("$this->root/$p");
        $cmds = [
            'panel' => 'cd '.escapeshellarg("$this->root/panel").' && '.$php.' bin/phpunit',
            'scaffold' => "$py {$s('scaffold/test_evolve.py')} && $py {$s('scaffold/test_vmrun.py')}",
            'executeur' => "$py {$s('scaffold/vmrun.py')} test",
            'defis' => "$py {$s('cibles/defis/test_app.py')}",
        ];
        if (!isset($cmds[$suite])) {
            return ['ok' => false, 'output' => "suite inconnue : $suite"];
        }
        exec($cmds[$suite].' 2>&1', $out, $rc);

        return ['ok' => 0 === $rc, 'output' => implode("\n", $out) ?: '(aucune sortie)'];
    }

    /** Remet une génération archivée dans scaffold/ (copie de fichiers : synchrone). */
    public function rollback(string $version): bool
    {
        if (!preg_match('/^[0-9a-f]{12}$/', $version) || !is_dir("$this->root/var/generations/$version")) {
            return false;
        }
        exec($this->cmd(["$this->root/.venv/bin/python", "$this->root/scaffold/evolve.py", 'rollback', $version]).' 2>&1', $out, $rc);

        return 0 === $rc;
    }

    public function currentVersion(): ?string
    {
        return exec($this->cmd(["$this->root/.venv/bin/python", "$this->root/scaffold/vmrun.py", 'version'])) ?: null;
    }

    /** @return list<string> versions archivées dans var/generations (retour arrière possible) */
    public function archived(): array
    {
        return array_map('basename', glob("$this->root/var/generations/[0-9a-f]*", \GLOB_ONLYDIR) ?: []);
    }

    public function modelUp(): bool
    {
        $ctx = stream_context_create(['http' => ['timeout' => 1]]);

        return false !== @file_get_contents('http://127.0.0.1:8080/v1/models', false, $ctx);
    }

    /** @return array<string, string> état UTM de chaque VM du labo (started, stopped…) */
    public function vms(): array
    {
        $out = [];
        foreach (self::VMS as $vm) {
            $out[$vm] = exec($this->cmd([self::UTMCTL, 'status', $vm]).' 2>/dev/null') ?: 'inconnu';
        }

        return $out;
    }

    private function python(string $script, string ...$args): void
    {
        $this->detach(["$this->root/.venv/bin/python", "$this->root/scaffold/$script", ...$args]);
    }

    /** Lance le script détaché : il survit à la fin de la requête HTTP. */
    private function spawn(string $script, string ...$args): void
    {
        $this->detach(["$this->root/scripts/$script", ...$args]);
    }

    private function detach(array $argv): void
    {
        @mkdir("$this->root/logs");
        exec('/usr/bin/nohup '.$this->cmd($argv).' >> '.escapeshellarg("$this->root/logs/lab-panel.out").' 2>&1 &');
    }

    private function cmd(array $argv): string
    {
        return implode(' ', array_map('escapeshellarg', $argv));
    }
}
