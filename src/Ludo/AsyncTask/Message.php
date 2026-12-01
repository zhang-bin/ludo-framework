<?php

namespace Ludo\AsyncTask;


/**
 * Message payload
 *
 * @package Ludo\AsyncTask
 */
class Message implements MessageInterface
{
    /**
     * @var int current handle times
     */
    public int $handleTimes = 0;

    /**
     * Message constructor.
     *
     * @param JobInterface $job
     */
    public function __construct(
        protected readonly JobInterface $job,
    ) {
    }

    /**
     * Get current job object
     *
     * @return JobInterface
     */
    public function job(): JobInterface
    {
        return $this->job;
    }

    /**
     * Whether the queue should handle job again
     *
     * @return bool
     */
    public function shouldHandleAgain(): bool
    {
        return ($this->job->getMaxHandleTimes() > $this->handleTimes++);
    }
}