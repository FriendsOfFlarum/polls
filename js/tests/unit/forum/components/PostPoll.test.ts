import mq from 'mithril-query';
import bootstrapForum from '../../../bootstrap';
import { makeOption, makePoll } from '../../../factory';
import PostPoll from '../../../../src/forum/components/PostPoll';

beforeAll(() => bootstrapForum());

function render(attributes: Record<string, unknown>) {
  return mq(PostPoll, { poll: makePoll({ canEdit: true, ...attributes }, [makeOption()]) });
}

describe('PostPoll', () => {
  it('offers the voters to someone who may see them', () => {
    expect(render({ canSeeVoters: true })).toHaveElement('.Poll-controls .fa-poll');
  });

  it('offers no voters on a public poll to someone who may not see them', () => {
    expect(render({ publicPoll: true })).not.toHaveElement('.Poll-controls .fa-poll');
  });
});
