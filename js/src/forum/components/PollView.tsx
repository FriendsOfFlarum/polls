import type Mithril from 'mithril';
import ItemList from 'flarum/common/utils/ItemList';
import AbstractPoll from './Poll/AbstractPoll';
import PollControls from '../utils/PollControls';

export default class PollView extends AbstractPoll {
  className(): string {
    return 'Poll';
  }

  controlItems(): ItemList<Mithril.Children> {
    return super.controlItems().merge(PollControls.controls(this.attrs.poll, this));
  }
}
