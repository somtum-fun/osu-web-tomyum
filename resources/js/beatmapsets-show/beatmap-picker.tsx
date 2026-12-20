// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

import DifficultyBadge from 'components/difficulty-badge';
import Portal from 'components/portal';
import BeatmapExtendedJson from 'interfaces/beatmap-extended-json';
import { action, makeObservable, observable } from 'mobx';
import { observer } from 'mobx-react';
import * as React from 'react';
import { getDiffColour } from 'utils/beatmap-helper';
import { classWithModifiers } from 'utils/css';
import BeatmapSelection from './beatmap-selection';

// What the picker shows and changes: the beatmap page's controller, or the discussion page's state.
export interface PickerState {
  beatmapUrl(beatmap: BeatmapExtendedJson): string;
  readonly currentBeatmap: BeatmapExtendedJson;
  readonly currentBeatmaps: readonly BeatmapExtendedJson[];
  hoveredBeatmap: BeatmapExtendedJson | null;
  setCurrentBeatmap(beatmap: BeatmapExtendedJson): void;
}

interface Props {
  controller: PickerState;
  // Who mapped a difficulty, for the list ("mapped by …"); from the header.
  renderMappers: (beatmap: BeatmapExtendedJson) => React.ReactNode;
}

const maxStarChipCount = 12;

@observer
export default class BeatmapPicker extends React.Component<Props> {
  private readonly buttonRef = React.createRef<HTMLButtonElement>();
  @observable private listOpen = false;
  @observable private listPosition = { left: 0, top: 0 };

  constructor(props: Props) {
    super(props);
    makeObservable(this);
  }

  componentDidUpdate() {
    if (this.listOpen) {
      document.addEventListener('keydown', this.handleKeyDown);
    } else {
      document.removeEventListener('keydown', this.handleKeyDown);
    }
  }

  componentWillUnmount() {
    document.removeEventListener('keydown', this.handleKeyDown);
  }

  render() {
    const beatmaps = this.props.controller.currentBeatmaps;
    if (beatmaps.length <= 1) {
      return null;
    }

    const showStarRating = beatmaps.length <= maxStarChipCount;

    return (
      <div className='beatmapset-beatmap-picker'>
        <button
          ref={this.buttonRef}
          aria-expanded={this.listOpen}
          aria-haspopup='listbox'
          className={classWithModifiers('beatmapset-beatmap-picker__list-button', { open: this.listOpen })}
          onClick={this.handleToggle}
          title='All difficulties'
          type='button'
        >
          <span className='fas fa-list-ul' />
          <span className='beatmapset-beatmap-picker__list-count'>{beatmaps.length}</span>
          <span className={`beatmapset-beatmap-picker__list-caret fas fa-caret-${this.listOpen ? 'up' : 'down'}`} />
        </button>

        <div className='beatmapset-beatmap-picker__items'>
          {beatmaps.map((beatmap) => (
            <BeatmapSelection
              key={beatmap.id}
              beatmap={beatmap}
              controller={this.props.controller}
              showStarRating={showStarRating}
            />
          ))}
        </div>

        {this.listOpen && this.renderList()}
      </div>
    );
  }

  private findBeatmapById(id: string | undefined) {
    if (id == null) return null;
    const numericId = Number(id);
    return this.props.controller.currentBeatmaps.find((b) => b.id === numericId) ?? null;
  }

  @action
  private readonly handleClose = () => {
    this.listOpen = false;
    this.props.controller.hoveredBeatmap = null;
  };

  @action
  private readonly handleItemMouseEnter = (e: React.MouseEvent<HTMLElement>) => {
    const beatmap = this.findBeatmapById(e.currentTarget.dataset.beatmapId);
    if (beatmap != null) {
      this.props.controller.hoveredBeatmap = beatmap;
    }
  };

  @action
  private readonly handleItemMouseLeave = () => {
    this.props.controller.hoveredBeatmap = null;
  };

  private readonly handleKeyDown = (e: KeyboardEvent) => {
    if (e.key === 'Escape') {
      this.handleClose();
    }
  };

  private readonly handleMappersClick = (e: React.MouseEvent) => {
    e.stopPropagation();
  };

  @action
  private readonly handleSelectItem = (e: React.MouseEvent<HTMLElement>) => {
    e.preventDefault();
    const beatmap = this.findBeatmapById(e.currentTarget.dataset.beatmapId);
    if (beatmap != null) {
      this.props.controller.setCurrentBeatmap(beatmap);
    }
    this.handleClose();
  };

  @action
  private readonly handleToggle = () => {
    const button = this.buttonRef.current;
    if (button != null) {
      const rect = button.getBoundingClientRect();
      const width = Math.min(460, window.innerWidth - 32);
      const estimatedHeight = Math.min(window.innerHeight * 0.6, this.props.controller.currentBeatmaps.length * 34 + 12);
      const spaceBelow = window.innerHeight - rect.bottom - 12;
      const top = spaceBelow >= Math.min(200, estimatedHeight)
        ? rect.bottom + 6 + window.scrollY
        : Math.max(70, rect.top - estimatedHeight - 6) + window.scrollY;

      this.listPosition = {
        left: Math.max(16, Math.min(rect.left, window.innerWidth - width - 16)) + window.scrollX,
        top,
      };
    }
    this.listOpen = !this.listOpen;
  };

  private renderList() {
    const controller = this.props.controller;

    return (
      <Portal>
        <div className='beatmapset-beatmap-picker__dim' onClick={this.handleClose} />
        <div
          className='beatmapset-beatmap-picker__list u-fancy-scrollbar'
          role='listbox'
          style={{ left: this.listPosition.left, top: this.listPosition.top }}
        >
          {controller.currentBeatmaps.map((beatmap) => {
            const active = beatmap.id === controller.currentBeatmap.id;
            const mappers = this.props.renderMappers(beatmap);

            return (
              <div
                key={beatmap.id}
                aria-selected={active}
                className={classWithModifiers('beatmapset-beatmap-picker__list-item', { active })}
                data-beatmap-id={beatmap.id}
                onMouseEnter={this.handleItemMouseEnter}
                onMouseLeave={this.handleItemMouseLeave}
                role='option'
                style={{ '--diff': getDiffColour(beatmap.difficulty_rating) } as React.CSSProperties}
              >
                <a
                  className='beatmapset-beatmap-picker__list-link'
                  data-beatmap-id={beatmap.id}
                  href={controller.beatmapUrl(beatmap)}
                  onClick={this.handleSelectItem}
                >
                  <span className={`beatmapset-beatmap-picker__list-ruleset fal fa-extra-mode-${beatmap.mode}`} />
                  <DifficultyBadge rating={beatmap.difficulty_rating} />
                  <span className='beatmapset-beatmap-picker__list-version u-ellipsis-overflow'>{beatmap.version}</span>
                </a>
                {mappers != null && (
                  <span className='beatmapset-beatmap-picker__list-mappers u-ellipsis-overflow' onClick={this.handleMappersClick}>
                    {mappers}
                  </span>
                )}
                {active && (
                  <span className='beatmapset-beatmap-picker__list-check fas fa-check' />
                )}
              </div>
            );
          })}
        </div>
      </Portal>
    );
  }
}
