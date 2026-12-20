// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

import { FilterKey } from 'beatmapset-search-filters';
import { action, computed, makeObservable } from 'mobx';
import { observer } from 'mobx-react';
import core from 'osu-core-singleton';
import * as React from 'react';
import { classWithModifiers, ModifiersExtended } from 'utils/css';
import { formatNumber } from 'utils/html';
import { FilterOption } from './available-filters';

interface Props {
  modifiers?: ModifiersExtended;
  multiselect: boolean;
  name: FilterKey;
  options: FilterOption[];
  title?: string;
  // TomYum: statuses as coloured pills, ranks as grade badges (the search design proposal)
  variant?: 'grade' | 'pill';
}

@observer
export class SearchFilter extends React.Component<Props> {
  private get controller() {
    return core.beatmapsetSearchController;
  }

  @computed
  private get currentSelection() {
    const optionKeys = this.options.map((option) => option.id);

    const filters = this.controller.getFilters(this.props.name)?.filter((option) => optionKeys.includes(option));
    return new Set<string | null>(filters);
  }

  @computed
  private get options() {
    // normalize option keys
    return this.props.options.map((option) => ({
      id: option.id == null ? null : String(option.id),
      name: option.name,
    }));
  }

  constructor(props: Props) {
    super(props);
    makeObservable(this);
  }

  render() {
    return (
      <div className={classWithModifiers('beatmapsets-search-filter', this.props.modifiers)}>
        {this.props.title != null && <span className='beatmapsets-search-filter__header'>{this.props.title}</span>}
        <div className='beatmapsets-search-filter__items'>
          {this.options.map(this.renderOption)}
        </div>
      </div>
    );
  }

  private href(id: string | null) {
    return this.controller.filters.href(this.props.name, this.newSelection(id) );
  }

  private isSelected(key: string | null) {
    if (key == null && this.currentSelection.size === 0) return true;

    return this.currentSelection.has(key);
  }

  // TODO: rename
  private newSelection(key: string | null) {
    const newSet = this.props.multiselect ? new Set(this.currentSelection) : new Set<string | null>();
    if (this.isSelected(key)) {
      newSet.delete(key);
    } else {
      newSet.add(key);
    }

    const value = [...newSet.values()].filter((x) => x != null).join('.');
    return value.length === 0 ? null : value;
  }

  private readonly renderOption = (option: { id: string | null; name: string }) => {
    const selected = this.isSelected(option.id);
    const cssClasses = classWithModifiers('beatmapsets-search-filter__item', this.props.variant, {
      active: selected,
      'featured-artists': option.id === 'featured_artists',
      graveyard: this.props.variant === 'pill' && option.id === 'graveyard',
    });

    let text = option.name;
    if (this.props.name === 'general' && option.id === 'recommended' && this.controller.recommendedDifficulty != null) {
      text += ` (${formatNumber(this.controller.recommendedDifficulty, 2)})`;
    }
    // FIXME: do an actual navigation
    return (
      <a
        key={option.id}
        aria-current={selected ? 'true' : undefined}
        className={cssClasses}
        data-filter-value={option.id}
        href={this.href(option.id)}
        onClick={this.select}
        style={this.props.variant === 'pill' ? {
          // statuses without their own colours (any, leaderboard, favourites, mine) are mint
          '--pill-bg': `hsl(var(--beatmapset-${option.id}-bg-hsl, var(--hsl-c2)))`,
          '--pill-colour': `var(--beatmapset-${option.id}-colour, hsl(var(--hsl-b4)))`,
        } as React.CSSProperties : undefined}
        title={this.props.variant === 'grade' ? text : undefined}
      >
        {this.props.variant === 'grade' ? (
          <span className={`score-rank score-rank--${option.id ?? ''}`} />
        ) : this.props.variant === 'pill' ? (
          <>
            <span className='beatmapsets-search-filter__pill-dot' />
            <span className='beatmapsets-search-filter__pill-label'>{text}</span>
          </>
        ) : text}
      </a>
    );
  };

  @action
  private readonly select = (e: React.MouseEvent<HTMLAnchorElement>) => {
    e.preventDefault();
    const key = e.currentTarget.dataset.filterValue ?? null;

    this.controller.filters.update(this.props.name, this.newSelection(key));
  };
}
