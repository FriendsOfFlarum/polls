import mq from 'mithril-query';
import app from 'flarum/forum/app';
import RequestError from 'flarum/common/utils/RequestError';
import { jest } from '@jest/globals';
import bootstrapForum from '../../../bootstrap';
import { makePoll } from '../../../factory';
import VotingTrends from '../../../../src/forum/components/VotingTrends';
import type { VotesInHour } from '../../../../src/forum/utils/groupVotes';

beforeAll(() => bootstrapForum());

afterEach(() => jest.restoreAllMocks());

const tick = () => new Promise((resolve) => setTimeout(resolve));

// One for the response, one for the redraw that it asks for.
const flush = () => tick().then(tick);

// Local noon, so that a test means the same day in every time zone.
const noon = (date: string, votes: number) => ({ hour: dayjs(`${date}T12:00:00`).toISOString(), votes });

async function open(respond: VotesInHour[] | (() => VotesInHour[]), attributes: Record<string, unknown> = { hasEnded: true }) {
  jest
    .spyOn(m, 'request')
    .mockImplementation((async () => ({ data: typeof respond === 'function' ? respond() : respond })) as unknown as typeof m.request);

  const out = mq(VotingTrends, { poll: makePoll(attributes) });

  // mithril-query does not listen to m.redraw(), which redraws in the next frame.
  jest.spyOn(m, 'redraw').mockImplementation((() => setTimeout(() => out.redraw())) as unknown as typeof m.redraw);

  await flush();

  return out;
}

type Output = ReturnType<typeof mq>;

const text = (out: Output, selector: string) => out.rootEl.querySelector(selector)?.textContent;
const slider = (out: Output) => out.rootEl.querySelector('.VotingTrends-plot input') as HTMLInputElement;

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

  it('shows one message and another try when loading fails', async () => {
    let fails = true;
    const out = await open(() => {
      if (fails) throw new RequestError(500, '', { url: '' }, new XMLHttpRequest());

      return [noon('2025-03-01', 3)];
    });

    expect(out.find('.VotesModal-error')).toHaveLength(1);
    expect(Object.keys(app.alerts.getActiveAlerts())).toHaveLength(0);

    fails = false;
    out.click('.VotesModal-error .Button');
    await flush();

    expect(out).toHaveElement('.VotingTrends-chart');
  });
});
