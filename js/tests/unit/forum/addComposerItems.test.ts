import { describe, expect, test, beforeAll } from '@jest/globals';
import app from 'flarum/forum/app';
import ReplyComposer from 'flarum/forum/components/ReplyComposer';
import DiscussionComposer from 'flarum/forum/components/DiscussionComposer';
import type ComposerState from 'flarum/forum/states/ComposerState';
import type Discussion from 'flarum/common/models/Discussion';
import bootstrapForum from '../../bootstrap';
import addComposerItems, { focusEditorOnOpen } from '../../../src/forum/addComposerItems';

beforeAll(() => {
  bootstrapForum();
  // The forum bundle registers core's modules; the test app has to do it by hand
  // for the extensions by module name to land.
  flarum.reg.add('core', 'forum/components/ReplyComposer', ReplyComposer);
  flarum.reg.add('core', 'forum/components/DiscussionComposer', DiscussionComposer);
  addComposerItems();
  // A new discussion has no discussion to ask, so the button follows the forum's permission.
  app.forum.pushAttributes({ canStartPolls: true });
});

function headerKeys(Composer: typeof ReplyComposer | typeof DiscussionComposer, discussion?: Discussion): string[] {
  const composer = new Composer();
  // Only the parts the header reads: the poll button looks at `fields` and the body's discussion.
  const state = { fields: {}, body: { attrs: { discussion } } } as unknown as ComposerState;
  Object.assign(composer, { attrs: { discussion, composer: state }, composer: state });

  return composer
    .headerItems()
    .toArray()
    .map((item) => item.itemName);
}

function replyTo(): Discussion {
  return app.store.createRecord<Discussion>('discussions', {
    id: '1',
    attributes: { title: 'A discussion', slug: '1-a-discussion', canStartPoll: true },
  });
}

describe('poll button in the composer header', () => {
  // Phones lift the first header item into the top bar, so in a reply the
  // discussion title has to stay first.
  test('comes after the discussion title in a reply', () => {
    const keys = headerKeys(ReplyComposer, replyTo());

    expect(keys).toContain('polls');
    expect(keys[0]).toBe('title');
  });

  // Between the "Start a discussion" heading and the title field, as before.
  test('keeps its place in a new discussion', () => {
    const keys = headerKeys(DiscussionComposer);

    expect(keys).toContain('polls');
    expect(keys.indexOf('polls')).toBeGreaterThan(keys.indexOf('title'));
    expect(keys.indexOf('polls')).toBeLessThan(keys.indexOf('discussionTitle'));
  });
});

describe('focusEditorOnOpen', () => {
  test('points the composer focus at the text editor', () => {
    const composerBody = { focusOnSelector: null as null | (() => string) };

    focusEditorOnOpen(composerBody);

    expect(composerBody.focusOnSelector?.()).toBe('.TextEditor-editor');
  });

  test('keeps a selector that is already set', () => {
    const own = () => '.Custom-field';
    const composerBody = { focusOnSelector: own as null | (() => string) };

    focusEditorOnOpen(composerBody);

    expect(composerBody.focusOnSelector).toBe(own);
  });
});
