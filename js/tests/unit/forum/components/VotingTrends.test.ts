import mq from 'mithril-query';
import app from 'flarum/forum/app';
import { jest } from '@jest/globals';
import bootstrapForum from '../../../bootstrap';
import { makePoll } from '../../../factory';
import VotingTrends from '../../../../src/forum/components/VotingTrends';

beforeAll(() => bootstrapForum());

afterEach(() => jest.restoreAllMocks());

const flush = () => new Promise((resolve) => setTimeout(resolve));

// Local noon, so that a test means the same day in every time zone.
const noon = (date: string, votes: number) => ({ hour: dayjs(`${date}T12:00:00`).toISOString(), votes });

async function open(data: { hour: string; votes: number }[], attributes: Record<string, unknown> = { hasEnded: true }) {
  jest.spyOn(app, 'request').mockResolvedValue({ data } as any);

  const out = mq(VotingTrends, { poll: makePoll(attributes) });

  await flush();
  out.redraw();

  return out;
}

const text = (out: any, selector: string) => out.rootEl.querySelector(selector)?.textContent;
const slider = (out: any): HTMLInputElement => out.rootEl.querySelector('.VotingTrends-plot input');

describe('VotingTrends', () => {
  it('sums up the votes and names the strongest day', async () => {
    const out = await open([noon('2025-03-01', 2), noon('2025-03-04', 5), noon('2025-03-05', 1)]);

    expect(text(out, '.VotingTrends-summary')).toBe('Total votes8Strongest dayMar 4, 2025 5 votes');
  });

  it('gives a day without votes a 0', async () => {
    const out = await open([noon('2025-03-01', 2), noon('2025-03-04', 5)]);

    expect(out.rootEl.querySelector('.VotingTrends-line')!.getAttribute('points')!.split(' ')).toHaveLength(4);

    slider(out).value = '1';
    out.trigger('.VotingTrends-plot input', 'input');

    expect(text(out, '.VotingTrends-readout')).toBe('0 votes Mar 2, 2025');
    expect(slider(out).getAttribute('aria-valuetext')).toBe('Mar 2, 2025, 0 votes');
  });

  it('goes on until today while the poll runs', async () => {
    const out = await open([{ hour: dayjs().subtract(9, 'day').toISOString(), votes: 1 }], { hasEnded: false });

    expect(slider(out).max).toBe('9');
  });

  it('puts the days of a week together', async () => {
    const out = await open([noon('2025-03-03', 2), noon('2025-03-06', 5), noon('2025-03-12', 1)]);

    out.click('.VotingTrends-units .Button:last-child');

    expect(slider(out).max).toBe('1');

    slider(out).value = '0';
    out.trigger('.VotingTrends-plot input', 'input');

    expect(text(out, '.VotingTrends-readout')).toBe('7 votes Mar 2, 2025 – Mar 8, 2025');
  });

  it('marks the point of a single day', async () => {
    const out = await open([noon('2025-03-01', 3)]);

    expect(out).toHaveElement('.VotingTrends-marker');
    expect(out).not.toHaveElement('.VotingTrends-line');
    expect(out.find('.VotingTrends-dates span')).toHaveLength(1);
  });

  it('tells when there are no votes', async () => {
    const out = await open([]);

    expect(out).toHaveElement('.Placeholder');
    expect(out).not.toHaveElement('.VotingTrends-chart');
  });

  it('offers another try when loading failed', async () => {
    const request = jest.spyOn(app, 'request').mockRejectedValueOnce(new Error('offline'));
    const out = mq(VotingTrends, { poll: makePoll({ hasEnded: true }) });

    await flush();
    out.redraw();
    expect(out).toHaveElement('.VotesModal-error');

    request.mockResolvedValue({ data: [noon('2025-03-01', 3)] } as any);
    out.click('.VotesModal-error .Button');
    await flush();
    out.redraw();

    expect(out).toHaveElement('.VotingTrends-chart');
  });
});
