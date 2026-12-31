import mq from 'mithril-query';
import app from 'flarum/forum/app';
import { extend } from 'flarum/common/extend';
import RequestError from 'flarum/common/utils/RequestError';
import type Mithril from 'mithril';
import type { ApiPayloadPlural } from 'flarum/common/Store';
import type { PaginatedListRequestParams } from 'flarum/common/states/PaginatedListState';
import type ItemList from 'flarum/common/utils/ItemList';
import { jest } from '@jest/globals';
import bootstrapForum from '../../../bootstrap';
import { makeOption, makePoll, resetIds } from '../../../factory';
import ListVotersModal from '../../../../src/forum/components/ListVotersModal';
import PollOption from '../../../../src/forum/models/PollOption';
import PollVoterListState from '../../../../src/forum/states/PollVoterListState';

beforeAll(() => bootstrapForum());

beforeEach(() => {
  bootstrapForum();
  resetIds();
  app.alerts.clear();
});

afterEach(() => jest.restoreAllMocks());

function votesPage(from: number, count: number, next?: string): ApiPayloadPlural {
  const ids = Array.from({ length: count }, (_, i) => String(from + i));

  return {
    data: ids.map((id) => ({ type: 'poll_votes', id, attributes: {}, relationships: { user: { data: { type: 'users', id } } } })),
    included: ids.map((id) => ({ type: 'users', id, attributes: { username: `user${id}`, displayName: `User ${id}`, slug: `user${id}` } })),
    links: { first: 'https://example.com/api/poll_votes', next },
  };
}

const NEXT = 'https://example.com/api/poll_votes?page[offset]=20';

type Query = { filter: { option: string }; page: { offset: number; limit: number } };

function mockRequests(respond: (query: Query) => ApiPayloadPlural) {
  const queries: Query[] = [];

  jest.spyOn(m, 'request').mockImplementation((async (options: { params: Query }) => {
    queries.push(options.params);

    return respond(options.params);
  }) as unknown as typeof m.request);

  return queries;
}

function fail(): never {
  throw new RequestError(500, '', { url: '' }, new XMLHttpRequest());
}

const tick = () => new Promise((resolve) => setTimeout(resolve));

// One for the response, one for the redraw that it asks for.
const flush = () => tick().then(tick);

function open(options: PollOption[], attributes: Record<string, unknown> = { canSeeVoters: true }) {
  const poll = makePoll(attributes, options);
  const out = mq(ListVotersModal, { poll, state: {}, animateShow: () => {}, animateHide: () => {} });

  // mithril-query does not listen to m.redraw(), which redraws in the next frame.
  jest.spyOn(m, 'redraw').mockImplementation((() => setTimeout(() => out.redraw())) as unknown as typeof m.redraw);

  return { out, poll };
}

// extend() alone would stay in place for the tests that follow.
function extendForTest(prototype: any, method: string, callback: (value: any) => void) {
  jest.spyOn(prototype, method);
  extend(prototype, method, callback);
}

const toggle = (option: number) => `.VotesModal-option:nth-child(${option}) .VotesModal-toggle`;

describe('ListVotersModal', () => {
  it('loads only the first option with votes', async () => {
    const queries = mockRequests(() => votesPage(100, 1));
    const { out } = open([0, 3, 2, 1].map((voteCount) => makeOption({ voteCount })));

    expect(out.find('.LoadingIndicator')).toHaveLength(1);

    await flush();

    expect(queries).toEqual([{ filter: { option: '2' }, page: { offset: 0, limit: 20 } }]);
    expect(out.find('.VotesModal-toggle').map((button) => button.getAttribute('aria-expanded'))).toEqual(['false', 'true', 'false', 'false']);
    expect(out.find('.VotesModal-voter')).toHaveLength(1);
  });

  it('loads an option once, when it is first opened', async () => {
    const queries = mockRequests(({ filter }) => votesPage(Number(filter.option) * 100, 1));
    const { out } = open([makeOption({ voteCount: 1 }), makeOption({ voteCount: 1 })]);

    await flush();
    out.click(toggle(2));
    await flush();

    expect(out.find('.VotesModal-voter')).toHaveLength(2);

    out.click(toggle(2));
    expect(out.find('.VotesModal-voter')).toHaveLength(1);

    out.click(toggle(2));
    expect(out.find('.VotesModal-voter')).toHaveLength(2);
    expect(queries.map(({ filter }) => filter.option)).toEqual(['1', '2']);
  });

  it('shows the voters of an option whose count is out of date', async () => {
    mockRequests(() => ({ ...votesPage(100, 1), meta: { page: { total: 1 } } }));
    const { out } = open([makeOption({ voteCount: 0 })]);

    expect(out.find('.VotesModal-count')[0].textContent).toBe('0 votes');

    out.click(toggle(1));
    await flush();

    expect(out.find('.VotesModal-voter')).toHaveLength(1);
    expect(out.find('.VotesModal-count')[0].textContent).toBe('1 vote');
  });

  it('says so when an option has no voters', async () => {
    mockRequests(() => votesPage(100, 0));
    const { out } = open([makeOption()]);

    out.click(toggle(1));
    await flush();

    expect(out).toHaveElement('.Placeholder');
  });

  it('loads more voters of one option until there are none left', async () => {
    const queries = mockRequests(({ page }) => (page.offset ? votesPage(120, 5) : votesPage(100, 20, NEXT)));
    const { out } = open([makeOption({ voteCount: 25 })]);

    await flush();
    expect(out.find('.VotesModal-voter')).toHaveLength(20);

    out.click('.VotesModal-showMore');
    await flush();

    expect(queries[1]).toEqual({ filter: { option: '1' }, page: { offset: 20, limit: 20 } });
    expect(out.find('.VotesModal-voter')).toHaveLength(25);
    expect(out).not.toHaveElement('.VotesModal-showMore');
  });

  it('skips nobody when the API returns smaller pages than asked for', async () => {
    const queries = mockRequests(({ page }) => ({ ...votesPage(100 + page.offset, 10, NEXT), meta: { page: { limit: 10 } } }));
    const { out } = open([makeOption({ voteCount: 30 })]);

    await flush();
    out.click('.VotesModal-showMore');
    await flush();

    expect(queries.map(({ page }) => page.offset)).toEqual([0, 10]);
    expect(out.find('.VotesModal-voter')).toHaveLength(20);
  });

  it('sends the request parameters that an extension adds', async () => {
    const queries = mockRequests(() => votesPage(100, 1));
    extendForTest(PollVoterListState.prototype, 'requestParams', (params: PaginatedListRequestParams) => {
      params.include = ['user', 'user.groups'];
      params.sort = 'example';
    });
    open([makeOption({ voteCount: 1 })]);

    await flush();

    expect(queries).toEqual([{ filter: { option: '1' }, page: { offset: 0, limit: 20 }, include: 'user,user.groups', sort: 'example' }]);
  });

  it('shows one message and another try when the voters fail to load', async () => {
    let fails = true;
    mockRequests(() => (fails ? fail() : votesPage(100, 1)));
    const { out } = open([makeOption({ voteCount: 1 })]);

    await flush();

    expect(out.find('.VotesModal-error')).toHaveLength(1);
    expect(Object.keys(app.alerts.getActiveAlerts())).toHaveLength(0);

    fails = false;
    out.click('.VotesModal-error .Button');
    await flush();

    expect(out).not.toHaveElement('.VotesModal-error');
    expect(out.find('.VotesModal-voter')).toHaveLength(1);
  });

  it('keeps the loaded voters when the next ones fail to load', async () => {
    let fails = true;
    mockRequests(({ page }) => {
      if (!page.offset) return votesPage(100, 20, NEXT);

      return fails ? fail() : votesPage(120, 5);
    });
    const { out } = open([makeOption({ voteCount: 25 })]);

    await flush();
    out.click('.VotesModal-showMore');
    await flush();

    expect(out.find('.VotesModal-voter')).toHaveLength(20);
    expect(out.find('.VotesModal-error')).toHaveLength(1);
    expect(Object.keys(app.alerts.getActiveAlerts())).toHaveLength(0);

    fails = false;
    out.click('.VotesModal-error .Button');
    await flush();

    expect(out.find('.VotesModal-voter')).toHaveLength(25);
  });

  it('shows an option that is added while it is open', async () => {
    mockRequests(() => votesPage(100, 1));
    const { out, poll } = open([makeOption({ voteCount: 1 })]);

    await flush();

    const options = [...(poll.options() as PollOption[]), makeOption({ voteCount: 1 })];
    poll.pushData({ relationships: { options: { data: options.map((option) => ({ type: 'poll_options', id: option.id()! })) } } });
    out.redraw();
    out.click(toggle(2));
    await flush();

    expect(out.find('.VotesModal-voter')).toHaveLength(2);
  });

  it('has a tab for the trends, which load when it opens', async () => {
    const queries = mockRequests(() => votesPage(100, 1));
    const { out } = open([makeOption({ voteCount: 1 })], { canSeeVoters: true, canSeeVotingTrends: true });

    await flush();

    expect(out.find('[role=tab]')).toHaveLength(2);
    expect(out.find('.VotesModal-voter')).toHaveLength(1);
    expect(queries).toHaveLength(1);

    out.click('[role=tab]:last-child');

    expect(out).toHaveElement('.VotingTrends');
    expect(out).not.toHaveElement('.VotesModal-voter');
    expect(queries).toHaveLength(2);
  });

  it('shows the trends without tabs to someone who may not see the voters', () => {
    const queries = mockRequests(() => votesPage(100, 0));
    const { out } = open([makeOption({ voteCount: 1 })], { canSeeVoters: false, canSeeVotingTrends: true });

    expect(out).toHaveElement('.VotingTrends');
    expect(out).not.toHaveElement('[role=tab]');
    expect(queries).toHaveLength(1);
  });

  it('lets extensions change the options', () => {
    extendForTest(ListVotersModal.prototype, 'optionItems', (items: ItemList<Mithril.Children>) => {
      if (items.has('option-2')) items.setContent('option-2', m('.Extended'));
    });

    const { out } = open([makeOption(), makeOption()]);

    expect(out.find('.VotesModal-option')).toHaveLength(1);
    expect(out).toHaveElement('.Extended');
  });
});
