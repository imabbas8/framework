<?php

namespace Illuminate\Support\Testing\Fakes;

use Illuminate\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use RuntimeException;

use function str_starts_with;

trait DecryptsChainedJobs
{
    /**
     * Decrypt the given chained job if it was encrypted.
     *
     * @param  string  $job
     * @return string
     *
     * @throws \RuntimeException
     */
    protected function decryptChainedJob($job)
    {
        if (str_starts_with($job, 'O:')) {
            return $job;
        }

        $container = Container::getInstance();

        if (! $container->bound(Encrypter::class)) {
            throw new RuntimeException(
                'Unable to decrypt chained job without an encrypter bound in the container.'
            );
        }

        return $container->make(Encrypter::class)->decrypt($job);
    }

    /**
     * Unserialize the given chained job, decrypting it first if necessary.
     *
     * @param  string  $job
     * @return mixed
     */
    protected function unserializeChainedJob($job)
    {
        return unserialize($this->decryptChainedJob($job));
    }
}
