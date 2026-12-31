import mq from 'mithril-query';
import app from 'flarum/forum/app';
import { jest } from '@jest/globals';
import bootstrapForum from '../../../bootstrap';
import { makeOption, makePoll, resetIds } from '../../../factory';
import ListVotersModal from '../../../../src/forum/components/ListVotersModal';

beforeAll(() => bootstrapForum());

beforeEach(() => {
  bootstrapForum();
  resetIds();
});

afterEach(() => jest.restoreAllMocks());

function votesPage(from: number, count: number, next = false): any {
  const ids = Array.from({ length: count }, (_, i) => String(from + i));

  return app.store.pushPayload({
    data: ids.map((id) => ({ type: 'poll_votes', id, attributes: {}, relationships: { user: { data: { type: 'users', id } } } })),
    included: ids.map((id) => ({ type: 'users', id, attributes: { username: `user${id}`, displayName: `User ${id}`, slug: `user${id}` } })),
    links: next ? { next: 'https://example.com/api/poll_votes?page[offset]=20' } : {},
    meta: { page: { limit: 20 } },
  } as any);
}

const flush = () => new Promise((resolve) => setTimeout(resolve));

function open(attributes: Record<string, unknown> = { canSeeVoters: true }) {
  const options = [makeOption({ answer: 'Tea' }), makeOption({ answer: 'Coffee' })];
  const poll = makePoll(attributes, options);

  return mq(ListVotersModal, { poll, state: {}, animateShow: () => {}, animateHide: () => {} });
}

describe('ListVotersModal', () => {
  it('loads the first voters of each option', async () => {
    const find = jest.spyOn(app.store, 'find').mockImplementation(async () => votesPage(100, 0));
    const out = open();

    expect(out.find('.LoadingIndicator')).toHaveLength(2);

    await flush();
    out.redraw();

    expect(find.mock.calls.map(([type, params]: any) => [type, params.filter.option, params.page])).toEqual([
      ['poll_votes', '1', { offset: 0, limit: 20 }],
      ['poll_votes', '2', { offset: 0, limit: 20 }],
    ]);
    expect(out.find('.Placeholder')).toHaveLength(2);
  });

  it('shows more voters of one option until there are none left', async () => {
    const find = jest.spyOn(app.store, 'find').mockImplementation((async (_: string, params: any) => {
      if (params.filter.option === '2') return votesPage(200, 1);

      return params.page.offset ? votesPage(120, 5) : votesPage(100, 20, true);
    }) as any);
    const out = open();

    await flush();
    out.redraw();

    expect(out.find('.VotesModal-voter')).toHaveLength(21);
    expect(out.find('.VotesModal-showMore')).toHaveLength(1);

    out.click('.VotesModal-showMore');
    await flush();
    out.redraw();

    expect(find).toHaveBeenCalledTimes(3);
    expect(find.mock.calls[2][1]).toMatchObject({ filter: { option: '1' }, page: { offset: 20, limit: 20 } });
    expect(out.find('.VotesModal-voter')).toHaveLength(26);
    expect(out).not.toHaveElement('.VotesModal-showMore');
  });

  it('offers another try for the option that failed to load', async () => {
    let fails = true;
    jest.spyOn(app.store, 'find').mockImplementation((async (_: string, params: any) => {
      if (params.filter.option === '1' && fails) throw new Error('offline');

      return votesPage(params.filter.option === '1' ? 100 : 200, 1);
    }) as any);
    const out = open();

    await flush();
    out.redraw();

    expect(out.find('.VotesModal-error')).toHaveLength(1);
    expect(out.find('.VotesModal-voter')).toHaveLength(1);

    fails = false;
    out.click('.VotesModal-error .Button');
    await flush();
    out.redraw();

    expect(out).not.toHaveElement('.VotesModal-error');
    expect(out.find('.VotesModal-voter')).toHaveLength(2);
  });

  it('has a tab for the trends, which load when it opens', async () => {
    jest.spyOn(app.store, 'find').mockImplementation(async () => votesPage(100, 1));
    const request = jest.spyOn(app, 'request').mockResolvedValue({ data: [] } as any);
    const out = open({ canSeeVoters: true, canSeeVotingTrends: true });

    await flush();
    out.redraw();

    expect(out.find('[role=tab]')).toHaveLength(2);
    expect(out.find('.VotesModal-voter')).toHaveLength(2);
    expect(request).not.toHaveBeenCalled();

    out.click('[role=tab]:last-child');

    expect(out).toHaveElement('.VotingTrends');
    expect(out).not.toHaveElement('.VotesModal-voter');
    expect(request).toHaveBeenCalledTimes(1);
  });

  it('shows the trends without tabs to someone who may not see the voters', () => {
    const find = jest.spyOn(app.store, 'find');
    jest.spyOn(app, 'request').mockResolvedValue({ data: [] } as any);
    const out = open({ canSeeVoters: false, canSeeVotingTrends: true });

    expect(out).toHaveElement('.VotingTrends');
    expect(out).not.toHaveElement('[role=tab]');
    expect(find).not.toHaveBeenCalled();
  });
});
