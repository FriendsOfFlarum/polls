import type Mithril from 'mithril';
import app from 'flarum/forum/app';
import Page, { IPageAttrs } from 'flarum/common/components/Page';
import PageStructure from 'flarum/forum/components/PageStructure';
import Placeholder from 'flarum/common/components/Placeholder';
import ItemList from 'flarum/common/utils/ItemList';
import RequestError from 'flarum/common/utils/RequestError';
import PollModel from '../models/Poll';
import PollView from './PollView';
import PollPageHero from './PollPageHero';
import PollsIndexSidebar from './PollsIndexSidebar';

export default class PollViewPage extends Page<IPageAttrs> {
  loading: boolean = false;
  poll: PollModel | null = null;
  loadError: unknown = null;

  oninit(vnode: Mithril.Vnode<IPageAttrs, this>) {
    super.oninit(vnode);

    if (!app.forum.attribute<boolean>('globalPollsEnabled')) {
      m.route.set('/');
      return;
    }

    this.bodyClass = 'App--polls';

    const preloaded = app.preloadedApiDocument<PollModel>();

    if (preloaded) {
      this.poll = preloaded;
      this.setCurrent(preloaded);
      return;
    }

    const page = app.current;
    const id = m.route.param('id');
    const cached = app.store.getById<PollModel>('polls', id);

    // Listings load polls without their options, so only a cached poll that
    // already has them can be shown while the full record loads.
    if (cached?.options().length) {
      this.poll = cached;
      this.setCurrent(cached);
    } else {
      this.loading = true;
    }

    app.store.find<PollModel>('polls', id).then(
      (poll) => {
        if (app.current !== page) return;

        this.poll = poll;
        this.loading = false;
        this.setCurrent(poll);
        m.redraw();
      },
      (error) => {
        if (error instanceof RequestError && [403, 404].includes(error.status)) this.poll = null;

        this.loadError = error;
        this.loading = false;
        m.redraw();
      }
    );
  }

  setCurrent(poll: PollModel): void {
    app.current.set('poll', poll);
    app.setTitle(poll.question());
  }

  view(): Mithril.Children {
    return (
      <PageStructure className="PollViewPage" hero={this.hero.bind(this)} sidebar={this.sidebar.bind(this)} loading={this.loading}>
        {this.contentItems().toArray()}
      </PageStructure>
    );
  }

  hero(): Mithril.Children {
    return <PollPageHero />;
  }

  sidebar(): Mithril.Children {
    return <PollsIndexSidebar />;
  }

  contentItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    if (this.poll) {
      items.add('poll', <PollView poll={this.poll} />);
    } else if (this.loadError) {
      items.add('error', <Placeholder text={this.errorMessage()} />);
    }

    return items;
  }

  errorMessage(): Mithril.Children {
    return (this.loadError instanceof RequestError && this.loadError.alert?.content) || app.translator.trans('core.lib.error.generic_message');
  }
}
