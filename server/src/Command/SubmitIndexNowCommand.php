<?php

namespace App\Command;

use App\Seo\IndexNowState;
use App\Seo\SeoUrls;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Отправляет в IndexNow только новые и содержательно изменённые адреса.
 * Полный список каждый день больше не уходит.
 */
#[AsCommand(name: 'app:seo:indexnow', description: 'Submit changed indexable URLs to IndexNow (Yandex)')]
final class SubmitIndexNowCommand extends Command
{
    /** Лимит протокола на один запрос. */
    private const BATCH = 10000;

    public function __construct(
        private readonly SeoUrls $urls,
        private readonly IndexNowState $state,
        private readonly HttpClientInterface $http,
        #[Autowire('%env(INDEXNOW_KEY)%')] private readonly string $key,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Показать число адресов без отправки');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $previous = $this->state->read();
        $firstRun = $previous === [];
        $current = [];
        $changed = [];

        foreach ($this->urls->all() as $url) {
            $loc = $url['loc'];
            $fingerprint = $url['fingerprint'];
            $current[$loc] = $fingerprint;
            if ($firstRun) {
                // Первый запуск после выкладки: в поиск уходят только страницы, у которых появился lastmod.
                if ($this->isNewlyTimestamped($loc)) {
                    $changed[] = $loc;
                }
                continue;
            }
            if (!isset($previous[$loc]) || $previous[$loc] !== $fingerprint) {
                $changed[] = $loc;
            }
        }

        foreach (array_keys($previous) as $loc) {
            if (!isset($current[$loc])) {
                $changed[] = $loc;
            }
        }

        $changed = array_values(array_unique($changed));
        $output->writeln(sprintf('IndexNow: к отправке %d из %d', count($changed), count($current)));

        if ($input->getOption('dry-run')) {
            return Command::SUCCESS;
        }

        foreach (array_chunk($changed, self::BATCH) as $batch) {
            if ($batch === []) {
                continue;
            }
            $response = $this->http->request('POST', 'https://yandex.com/indexnow', [
                'json' => ['host' => parse_url(SeoUrls::HOST, PHP_URL_HOST), 'key' => $this->key,
                    'keyLocation' => SeoUrls::HOST . '/indexnow.txt', 'urlList' => $batch],
                'timeout' => 30,
            ]);
            $status = $response->getStatusCode();
            $output->writeln(sprintf('IndexNow: %d адресов, ответ %d', count($batch), $status));
            if ($status >= 400) {
                $output->writeln($response->getContent(false));

                return Command::FAILURE;
            }
        }

        $this->state->write($current);

        return Command::SUCCESS;
    }

    private function isNewlyTimestamped(string $loc): bool
    {
        $path = parse_url($loc, PHP_URL_PATH) ?: '/';

        return in_array($path, ['/', '/dayz-qe', '/dzsa-launcher-ne-rabotaet', '/krasnyy-launcher-dayz', '/dzsa-launcher', '/download'], true);
    }
}
