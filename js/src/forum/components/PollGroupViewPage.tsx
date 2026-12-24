import type Mithril from 'mithril';
import app from 'flarum/forum/app';
import Page, { IPageAttrs } from 'flarum/common/components/Page';
import PageStructure from 'flarum/forum/components/PageStructure';
import Placeholder from 'flarum/common/components/Placeholder';
import ItemList from 'flarum/common/utils/ItemList';
import RequestError from 'flarum/common/utils/RequestError';
import PollGroup from '../models/PollGroup';
import PollGroupListItem from './PollGroup/PollGroupListItem';
import PollPageHero from './PollPageHero';
import PollsIndexSidebar from './PollsIndexSidebar';

export default class PollGroupViewPage extends Page<IPageAttrs> {
  loading: boolean = false;
  pollGroup: PollGroup | null = null;
  loadError: unknown = null;

  oninit(vnode: Mithril.Vnode<IPageAttrs, this>) {
    super.oninit(vnode);

    if (!app.forum.attribute<boolean>('canViewPollGroups')) {
      m.route.set('/');
      return;
    }

    this.bodyClass = 'App--polls';

    const preloaded = app.preloadedApiDocument<PollGroup>();

    if (preloaded) {
      this.pollGroup = preloaded;
      app.setTitle(preloaded.name());
      return;
    }

    const page = app.current;
    const id = m.route.param('id');
    const cached = app.store.getById<PollGroup>('poll_groups', id);

    // The listing loads a group's polls without their options.
    if (cached && (cached.polls() ?? []).every((poll) => poll?.options().length)) {
      this.pollGroup = cached;
      app.setTitle(cached.name());
    } else {
      this.loading = true;
    }

    app.store.find<PollGroup>('poll_groups', id).then(
      (pollGroup) => {
        if (app.current !== page) return;

        this.pollGroup = pollGroup;
        this.loading = false;
        app.setTitle(pollGroup.name());
        m.redraw();
      },
      (error) => {
        if (error instanceof RequestError && [403, 404].includes(error.status)) this.pollGroup = null;

        this.loadError = error;
        this.loading = false;
        m.redraw();
      }
    );
  }

  view(): Mithril.Children {
    return (
      <PageStructure className="PollGroupViewPage" hero={this.hero.bind(this)} sidebar={this.sidebar.bind(this)} loading={this.loading}>
        {this.contentItems().toArray()}
      </PageStructure>
    );
  }

  hero(): Mithril.Children {
    return <PollPageHero title={this.pollGroup?.name()} icon="fas fa-layer-group" />;
  }

  sidebar(): Mithril.Children {
    return <PollsIndexSidebar />;
  }

  contentItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    if (this.pollGroup) {
      items.add('pollGroup', <PollGroupListItem pollGroup={this.pollGroup} />);
    } else if (this.loadError) {
      items.add('error', <Placeholder text={this.errorMessage()} />);
    }

    return items;
  }

  errorMessage(): Mithril.Children {
    return (this.loadError instanceof RequestError && this.loadError.alert?.content) || app.translator.trans('core.lib.error.generic_message');
  }
}
