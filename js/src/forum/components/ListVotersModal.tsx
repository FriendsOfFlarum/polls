import type Mithril from 'mithril';
import app from 'flarum/forum/app';
import Modal, { IInternalModalAttrs } from 'flarum/common/components/Modal';
import Avatar from 'flarum/common/components/Avatar';
import Button from 'flarum/common/components/Button';
import Link from 'flarum/common/components/Link';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import Placeholder from 'flarum/common/components/Placeholder';
import ItemList from 'flarum/common/utils/ItemList';
import username from 'flarum/common/helpers/username';
import User from 'flarum/common/models/User';
import PollModel from '../models/Poll';
import PollOption from '../models/PollOption';
import PollVote from '../models/PollVote';
import PollVoterListState from '../states/PollVoterListState';
import VotingTrends from './VotingTrends';

export interface IListVotersModalAttrs extends IInternalModalAttrs {
  poll: PollModel;
}

export interface VotesModalTab {
  label: Mithril.Children;
  content: () => Mithril.Children;
}

export default class ListVotersModal<CustomAttrs extends IListVotersModalAttrs = IListVotersModalAttrs> extends Modal<CustomAttrs> {
  protected voters: Record<string, PollVoterListState> = {};
  protected activeTab: string | null = null;

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void {
    super.oninit(vnode);

    if (!this.attrs.poll.canSeeVoters()) return;

    this.options().forEach((option) => {
      const state = new PollVoterListState(option);

      this.voters[option.id()!] = state;
      state.refresh();
    });
  }

  className(): string {
    return 'Modal--medium VotesModal';
  }

  title(): Mithril.Children {
    return app.translator.trans('fof-polls.forum.votes_modal.title');
  }

  content(): Mithril.Children {
    const tabs = this.tabItems().toArray();
    const active = tabs.find((tab) => tab.itemName === this.activeTab) ?? tabs[0];

    return (
      <>
        {this.tabBar(tabs, active)}
        <div className="Modal-body">{active?.content()}</div>
      </>
    );
  }

  tabItems(): ItemList<VotesModalTab> {
    const items = new ItemList<VotesModalTab>();
    const poll = this.attrs.poll;

    if (poll.canSeeVoters()) {
      items.add(
        'results',
        {
          label: app.translator.trans('fof-polls.forum.votes_modal.results_tab'),
          content: () => this.options().map((option) => this.optionContent(option)),
        },
        100
      );
    }

    if (poll.canSeeVotingTrends()) {
      items.add(
        'trends',
        {
          label: app.translator.trans('fof-polls.forum.votes_modal.trends_tab'),
          content: () => <VotingTrends poll={poll} />,
        },
        50
      );
    }

    return items;
  }

  protected tabBar(tabs: (VotesModalTab & { itemName: string })[], active?: VotesModalTab): Mithril.Children {
    if (tabs.length < 2) return null;

    return (
      <div className="Tabs">
        <div className="Tabs-nav" role="tablist">
          {tabs.map((tab) => (
            <Button
              className="Button Button--link"
              role="tab"
              active={tab === active}
              aria-selected={String(tab === active)}
              onclick={() => (this.activeTab = tab.itemName)}
            >
              {tab.label}
            </Button>
          ))}
        </div>
      </div>
    );
  }

  protected options(): PollOption[] {
    return (this.attrs.poll.options() || []) as PollOption[];
  }

  optionContent(option: PollOption): Mithril.Children {
    return (
      <div className="VotesModal-option" key={option.id()}>
        <h3>{option.answer()}</h3>
        {this.voterList(this.voters[option.id()!])}
      </div>
    );
  }

  protected voterList(state: PollVoterListState): Mithril.Children {
    if (state.isInitialLoading()) return <LoadingIndicator />;
    if (state.failedToLoad()) return this.loadError(state);
    if (state.isEmpty()) return <Placeholder text={app.translator.trans('fof-polls.forum.modal.no_voters')} />;

    const votes = state.getPages().flatMap((page) => page.items as PollVote[]);

    return (
      <>
        <div className="VotesModal-list">{votes.map((vote) => this.voteContent(vote))}</div>
        {this.showMoreButton(state)}
      </>
    );
  }

  protected loadError(state: PollVoterListState): Mithril.Children {
    return (
      <div className="VotesModal-error" role="alert">
        <p>{app.translator.trans('fof-polls.forum.votes_modal.load_error')}</p>
        <Button className="Button" onclick={() => state.refresh()}>
          {app.translator.trans('fof-polls.forum.votes_modal.retry_button')}
        </Button>
      </div>
    );
  }

  protected showMoreButton(state: PollVoterListState): Mithril.Children {
    if (!state.hasNext()) return null;

    return (
      <Button className="Button VotesModal-showMore" loading={state.isLoadingNext()} onclick={() => state.loadNext()}>
        {app.translator.trans('fof-polls.forum.votes_modal.show_more_button')}
      </Button>
    );
  }

  voteContent(vote: PollVote): Mithril.Children {
    const user = vote.user() as User | null;

    // A vote outlives the account that cast it.
    if (!user) {
      return (
        <span className="VotesModal-voter" key={vote.id()}>
          <Avatar user={null} /> {username(user)}
        </span>
      );
    }

    return (
      <Link className="VotesModal-voter" href={app.route.user(user)} key={vote.id()}>
        <Avatar user={user} /> {username(user)}
      </Link>
    );
  }
}
