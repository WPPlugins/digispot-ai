/** One observation of the audit queue: when it was seen and how many pages were done. */
export interface QueueSample {
  at: number;
  done: number;
}

/** Only the recent pace counts: a run that sped up or slowed down shows it quickly. */
const WINDOW_MS = 120_000;
/** Too little history gives wild estimates; say nothing until there's enough. */
const MIN_SPAN_MS = 15_000;

/**
 * Keep the samples that matter for the estimate. A drop in `done` (a new run
 * started, or the queue was cleaned up) restarts the history.
 */
export function addQueueSample(samples: QueueSample[], next: QueueSample): QueueSample[] {
  const last = samples[samples.length - 1];
  if (last && next.done < last.done) return [next];
  return [...samples, next].filter((s) => next.at - s.at <= WINDOW_MS);
}

/**
 * Seconds until the queue is empty at the recent pace, or null when there
 * isn't enough history yet (or nothing has finished in the window).
 */
export function estimateSecondsLeft(samples: QueueSample[], remaining: number): number | null {
  if (remaining <= 0 || samples.length < 2) return null;
  const first = samples[0];
  const last = samples[samples.length - 1];
  const span = last.at - first.at;
  const finished = last.done - first.done;
  if (span < MIN_SPAN_MS || finished <= 0) return null;
  return Math.ceil((remaining * span) / finished / 1000);
}
