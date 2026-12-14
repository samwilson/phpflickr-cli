<?php

declare(strict_types=1);

namespace Samwilson\PhpFlickrCli\Command;

use DirectoryIterator;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use Samwilson\PhpFlickr\PhpFlickr;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Filesystem\Filesystem;

class ChecksumsCommand extends CommandBase
{
    protected string $tmpDir;

    private Client $client;

    public function __construct(string $name, Application $application)
    {
        parent::__construct($name, $application);
        $this->client = new Client();
    }

    protected function configure(): void
    {
        parent::configure();

        $this->setDescription($this->msg('command-checksums-desc'));

        $this->addOption('hash', null, InputOption::VALUE_OPTIONAL, $this->msg('option-hash-desc'), 'md5');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        parent::execute($input, $output);

        // Set up the temporary directory.
        $this->tmpDir = sys_get_temp_dir() . '/phpflickr-cli';
        $filesystem = new Filesystem();

        if (!$filesystem->exists($this->tmpDir)) {
            $filesystem->mkdir($this->tmpDir, 0755);
            $this->io->success($this->msg('created-tmp-dir', [$this->tmpDir]));
        }

        $flickr = $this->getFlickr($input);

        // Get all photos.
        $page = 1;

        do {
            $photos = $flickr->people()->getPhotos(
                'me',
                null,
                null,
                null,
                null,
                null,
                null,
                null,
                'url_o,tags,machine_tags,media,original_format',
                500,
                $page
            );
            $pageCount = (int) $photos['pages'];

            if (0 === $pageCount) {
                $this->io->warning($this->msg('no-photos-found'));

                return 0;
            }

            $this->io->writeln($this->msg('page-i-of-n', [$page, $photos['pages']]));

            // Process all photos of this page.
            foreach ($photos['photo'] as $photo) {
                $this->processPhoto($input, $flickr, $photo);
            }

            $page++;
        } while ($page <= $pageCount);

        // Clean up the temporary directory.
        $di = new DirectoryIterator($this->tmpDir);
        foreach ($di as $file) {
            if ($file->isFile() && !$file->isDot()) {
                unlink($file->getPathname());
            }
        }
        rmdir($this->tmpDir);
        $this->io->success($this->msg('deleted-tmp-dir', [$this->tmpDir]));

        return 0;
    }

    /**
     * @param string[] $photo
     * @throws Exception
     */
    protected function processPhoto(InputInterface $input, PhpFlickr $flickr, array $photo): void
    {
        $hashInfo = $this->getHashInfo($input);
        $shortUrl = $flickr->urls()->getShortUrl($photo['id']);

        // See if the photo has already got a checksum tag.
        preg_match("/(checksum:{$hashInfo['name']}=.*)/", $photo['tags'], $matches);

        if (isset($matches[1])) {
            // If it's already got a tag, do nothing more.
            $this->io->writeln($this->msg('already-has-checksum', [$photo['id'], $shortUrl]));

            return;
        }

        // Skip videos.
        if ($photo['media'] === 'video') {
            $params = [$photo['media'], $photo['id'], $shortUrl];
            $this->io->writeln($this->msg('skipping-media-type', $params));

            return;
        }

        // Download the file.
        $originalUrl = $photo['url_o'];
        $tmpFilename = $this->tmpDir . '/checksumming.' . $photo['originalformat'];
        try {
            $response = $this->client->get($originalUrl, [RequestOptions::SINK => fopen($tmpFilename, 'w+')]);
        } catch (Exception $exception) {
            // Stop processing if we've been rate-limited.
            if ($exception->getCode() === 429) {
                throw $exception;
            }
            // Otherwise report the error and try to carry on.
            $this->io->error($this->msg('unable-to-download', [$photo['id'], $shortUrl, $exception->getMessage()]));

            return;
        }

        if ($response->getStatusCode() !== 200) {
            $params = [$photo['id'], $shortUrl, 'HTTP ' . $response->getStatusCode()];
            $this->io->error($this->msg('unable-to-download', $params));

            return;
        }

        // Calculate the file's hash, and remove the temporary file.
        $fileHash = $hashInfo['function']($tmpFilename);

        if (file_exists($tmpFilename)) {
            unlink($tmpFilename);
        }

        // Upload the new tag if it's not already present.
        $hashTag = "checksum:{$hashInfo['name']}=$fileHash";
        $tagAdded = $flickr->photos()->addTags($photo['id'], [$hashTag]);

        if (isset($tagAdded['err'])) {
            throw new Exception($tagAdded['err']['msg']);
        }

        $this->io->writeln($this->msg('added-checksum', [$photo['id'], $shortUrl]));
    }
}
