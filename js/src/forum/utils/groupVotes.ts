import type { Dayjs } from 'dayjs';

export type VotesUnit = 'day' | 'week';

export interface VotesInHour {
  /** Start of the hour, in UTC. */
  hour: string;
  votes: number;
}

export interface VotesPoint {
  start: Dayjs;
  votes: number;
}

/**
 * Puts the votes into days or weeks of the viewer's time zone, without gaps
 * from the first vote to the last one, or to `until`.
 */
export default function groupVotes(hours: VotesInHour[], unit: VotesUnit, until?: Date): VotesPoint[] {
  if (!hours.length) return [];

  const votes = new Map<number, number>();

  hours.forEach((item) => {
    const start = dayjs(item.hour).startOf(unit).valueOf();

    votes.set(start, (votes.get(start) ?? 0) + item.votes);
  });

  const last = Math.max(...votes.keys(), until?.getTime() ?? 0);
  const points: VotesPoint[] = [];

  for (let start = dayjs(Math.min(...votes.keys())); start.valueOf() <= last; start = start.add(1, unit).startOf(unit)) {
    points.push({ start, votes: votes.get(start.valueOf()) ?? 0 });
  }

  return points;
}
