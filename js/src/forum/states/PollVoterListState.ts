import PaginatedListState, { PaginatedListRequestParams } from 'flarum/common/states/PaginatedListState';
import PollOption from '../models/PollOption';
import PollVote from '../models/PollVote';

export default class PollVoterListState extends PaginatedListState<PollVote> {
  constructor(protected option: PollOption) {
    super({}, 1, 20);
  }

  get type(): string {
    return 'poll_votes';
  }

  protected requestParams(): PaginatedListRequestParams {
    return { filter: { option: this.option.id()! }, include: 'user' };
  }

  /**
   * An option without votes still has a page, an empty one.
   */
  failedToLoad(): boolean {
    return !this.isLoading() && this.getPages().length === 0;
  }
}
