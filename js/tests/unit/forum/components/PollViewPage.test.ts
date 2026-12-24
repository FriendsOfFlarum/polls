import mq from 'mithril-query';
import app from 'flarum/forum/app';
import RequestError from 'flarum/common/utils/RequestError';
import PageState from 'flarum/common/states/PageState';
import { jest } from '@jest/globals';
import bootstrapForum from '../../../bootstrap';
import { makeOption, makePoll } from '../../../factory';
import PollViewPage from '../../../../src/forum/components/PollViewPage';
import PollGroupViewPage from '../../../../src/forum/components/PollGroupViewPage';

beforeAll(() => bootstrapForum());

let find: any;

beforeEach(() => {
  m.route.set = (() => {}) as any;
  m.route.get = () => '/polls/view/1';
  find = jest.spyOn(app.store, 'find');
});

afterEach(() => find.mockRestore());

function routeTo(id: string): void {
  m.route.param = ((key: string) => (key === 'id' ? id : undefined)) as any;
}

function requestError(status: number): RequestError {
  const error = new RequestError(status, null, {} as any, {} as any);
  error.alert = { type: 'error', content: 'The requested resource was not found.' } as any;

  return error;
}

function settle(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve));
}

describe('PollViewPage', () => {
  it('refetches a poll that was cached without its options', () => {
    const poll = makePoll({}, []);
    find.mockImplementation(() => new Promise(() => {}));
    routeTo(poll.id()!);

    const out = mq(PollViewPage, {});

    expect(find).toHaveBeenCalledWith('polls', poll.id());
    expect(out).not.toHaveElement('.Poll');
    expect(out).toHaveElement('.LoadingIndicator');
  });

  it('shows a cached poll straight away once it has its options', () => {
    const poll = makePoll({}, [makeOption(), makeOption()]);
    find.mockImplementation(() => new Promise(() => {}));
    routeTo(poll.id()!);

    const out = mq(PollViewPage, {});

    expect(out).toHaveElement('.Poll .PollOption');
  });

  it('shows the poll the server preloaded without requesting it again', () => {
    const poll = makePoll({}, [makeOption(), makeOption()]);
    const preloaded = jest.spyOn(app, 'preloadedApiDocument').mockReturnValue(poll as any);
    routeTo(poll.id()!);

    const out = mq(PollViewPage, {});

    expect(find).not.toHaveBeenCalled();
    expect(out).toHaveElement('.Poll .PollOption');

    preloaded.mockRestore();
  });

  it('says so when the poll cannot be loaded, instead of loading forever', async () => {
    find.mockImplementation(() => Promise.reject(requestError(404)));
    routeTo('99999');

    const out = mq(PollViewPage, {});
    await settle();
    out.redraw();

    expect(out).not.toHaveElement('.LoadingIndicator');
    expect(out.find('.Placeholder')[0].textContent).toBe('The requested resource was not found.');
  });

  it.each([403, 404])('replaces a cached poll with the error message on a %i', async (status) => {
    const record = makePoll({}, [makeOption(), makeOption()]);
    find.mockImplementation(() => Promise.reject(requestError(status)));
    routeTo(record.id()!);

    const out = mq(PollViewPage, {});
    expect(out).toHaveElement('.Poll .PollOption');

    await settle();
    out.redraw();

    expect(out).not.toHaveElement('.Poll .PollOption');
    expect(out.find('.Placeholder')[0].textContent).toBe('The requested resource was not found.');
  });

  it.each([0, 500])('keeps showing a cached poll when the request fails with a %i', async (status) => {
    const record = makePoll({}, [makeOption(), makeOption()]);
    find.mockImplementation(() => Promise.reject(requestError(status)));
    routeTo(record.id()!);

    const out = mq(PollViewPage, {});
    await settle();
    out.redraw();

    expect(out).toHaveElement('.Poll .PollOption');
  });

  it('leaves the title alone when the poll arrives after the visitor has left', async () => {
    const record = makePoll({}, [makeOption(), makeOption()]);
    let respond: (loaded: unknown) => void;
    find.mockImplementation(() => new Promise((resolve) => (respond = resolve)));
    routeTo('99999');

    mq(PollViewPage, {});
    app.current = new PageState(null);
    app.setTitle('Another page');
    respond!(record);
    await settle();

    expect(app.title).toBe('Another page');
  });
});

describe('PollGroupViewPage', () => {
  beforeEach(() => app.forum.pushAttributes({ canViewPollGroups: true }));

  function makeGroup(id: string, pollIds: string[]) {
    return app.store.pushPayload<any>({
      data: {
        type: 'poll_groups',
        id,
        attributes: { name: 'Release planning', canEdit: false, canDelete: false },
        relationships: { polls: { data: pollIds.map((pollId) => ({ type: 'polls', id: pollId })) } },
      },
    } as any);
  }

  it('refetches a group whose polls were cached without their options', () => {
    const poll = makePoll({}, []);
    const group = makeGroup('900', [poll.id()!]);
    find.mockImplementation(() => new Promise(() => {}));
    routeTo(group.id()!);

    const out = mq(PollGroupViewPage, {});

    expect(find).toHaveBeenCalledWith('poll_groups', group.id());
    expect(out).toHaveElement('.LoadingIndicator');
  });

  it('shows a cached group whose polls are complete', () => {
    const poll = makePoll({}, [makeOption(), makeOption()]);
    const group = makeGroup('901', [poll.id()!]);
    find.mockImplementation(() => new Promise(() => {}));
    routeTo(group.id()!);

    const out = mq(PollGroupViewPage, {});

    expect(out).toHaveElement('.PollGroupListItem');
    expect(out).not.toHaveElement('.LoadingIndicator');
  });

  it('shows the group the server preloaded without requesting it again', () => {
    const poll = makePoll({}, [makeOption(), makeOption()]);
    const group = makeGroup('902', [poll.id()!]);
    const preloaded = jest.spyOn(app, 'preloadedApiDocument').mockReturnValue(group as any);
    routeTo(group.id()!);

    const out = mq(PollGroupViewPage, {});

    expect(find).not.toHaveBeenCalled();
    expect(out).toHaveElement('.PollGroupListItem');

    preloaded.mockRestore();
  });

  it('says so when the group cannot be loaded, instead of loading forever', async () => {
    find.mockImplementation(() => Promise.reject(requestError(404)));
    routeTo('99999');

    const out = mq(PollGroupViewPage, {});
    await settle();
    out.redraw();

    expect(out).not.toHaveElement('.LoadingIndicator');
    expect(out.find('.Placeholder')[0].textContent).toBe('The requested resource was not found.');
  });

  it.each([403, 404])('replaces a cached group with the error message on a %i', async (status) => {
    const record = makeGroup('903', [makePoll({}, [makeOption(), makeOption()]).id()!]);
    find.mockImplementation(() => Promise.reject(requestError(status)));
    routeTo(record.id()!);

    const out = mq(PollGroupViewPage, {});
    expect(out).toHaveElement('.PollGroupListItem');

    await settle();
    out.redraw();

    expect(out).not.toHaveElement('.PollGroupListItem');
    expect(out.find('.Placeholder')[0].textContent).toBe('The requested resource was not found.');
  });

  it.each([0, 500])('keeps showing a cached group when the request fails with a %i', async (status) => {
    const record = makeGroup('903', [makePoll({}, [makeOption(), makeOption()]).id()!]);
    find.mockImplementation(() => Promise.reject(requestError(status)));
    routeTo(record.id()!);

    const out = mq(PollGroupViewPage, {});
    await settle();
    out.redraw();

    expect(out).toHaveElement('.PollGroupListItem');
  });

  it('leaves the title alone when the group arrives after the visitor has left', async () => {
    const record = makeGroup('903', [makePoll({}, [makeOption(), makeOption()]).id()!]);
    let respond: (loaded: unknown) => void;
    find.mockImplementation(() => new Promise((resolve) => (respond = resolve)));
    routeTo('99999');

    mq(PollGroupViewPage, {});
    app.current = new PageState(null);
    app.setTitle('Another page');
    respond!(record);
    await settle();

    expect(app.title).toBe('Another page');
  });
});
