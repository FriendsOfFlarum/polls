import { jest } from '@jest/globals';
import mq from 'mithril-query';
import app from 'flarum/forum/app';
import CommentPost from 'flarum/forum/components/CommentPost';
import bootstrapForum from '../../bootstrap';
import { makeOption, makePoll } from '../../factory';
import addPollsToPost from '../../../src/forum/addPollsToPost';
import PollState from '../../../src/forum/states/PollState';

beforeAll(() => {
  bootstrapForum();
  addPollsToPost();
});

it('redraws a retained comment post when staging votes or recovering from a failed submission', async () => {
  app.session.user = app.store.createRecord('users');
  const options = [makeOption(), makeOption(), makeOption()];
  const poll = makePoll({ canChangeVote: false, allowMultipleVotes: true, maxVotes: 2 }, options);
  app.store.pushPayload({ data: { type: 'discussions', id: '1', attributes: { slug: '1-poll' } } });
  const post = app.store.createRecord('posts', {
    id: '1',
    attributes: { number: 1, contentHtml: '<p>Pick two</p>' },
    relationships: { discussion: { data: { type: 'discussions', id: '1' } }, polls: { data: [{ type: 'polls', id: poll.id()! }] } },
  });
  const output = mq(CommentPost, { post });

  const change = (index: number) => {
    output.trigger(`.PollOption:nth-child(${index + 1}) input`, 'change', undefined);
  };

  let rejectVote!: (error: Error) => void;
  const voteRequest = new Promise<never>((_resolve, reject) => {
    rejectVote = reject;
  });
  const request = jest.spyOn(app, 'request').mockReturnValueOnce(voteRequest);
  const submission = jest.spyOn(PollState.prototype, 'onsubmit');

  try {
    expect(output).not.toHaveElement('.Poll-submit');
    change(0);
    expect(output).toHaveElement('.Poll-submit');
    change(1);
    expect(output.find('.PollOption--voted')).toHaveLength(2);
    change(0);
    change(1);
    expect(output).not.toHaveElement('.Poll-submit');

    change(0);
    output.click('.Poll-submit');
    expect(output).toHaveElement('.Poll-submit.loading');
    expect(output.find('.PollOption input:disabled')).toHaveLength(options.length);

    rejectVote(new Error('Vote could not be saved'));
    await submission.mock.results[0].value;
    output.redraw();

    expect(output).toHaveElement('.Poll-submit:not(.loading)');
    expect(output.find('.PollOption input:disabled')).toHaveLength(0);
    expect(output.find('.PollOption--voted')).toHaveLength(1);
  } finally {
    submission.mockRestore();
    request.mockRestore();
    output.onremove();
    app.session.user = null;
  }
});
