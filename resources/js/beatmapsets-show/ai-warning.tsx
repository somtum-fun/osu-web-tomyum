// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

import StringWithComponent from 'components/string-with-component';
import { route } from 'laroute';
import core from 'osu-core-singleton';
import * as React from 'react';
import { trans } from 'utils/lang';

interface Props {
  onClose: () => void;
}

export default class AiWarning extends React.PureComponent<Props> {
  render() {
    return (
      <div className='osu-page osu-page--generic'>
        <div className='ai-warning'>
          <div className='ai-warning__row ai-warning__row--icon'>
            <span className='fas fa-robot' />
          </div>

          <div className='ai-warning__row ai-warning__row--title'>
            {trans('beatmapsets.show.ai_warning.title')}
          </div>

          <div className='ai-warning__row ai-warning__row--details'>
            <StringWithComponent
              mappings={{
                policy_link: (
                  <a href='/wiki/Rules/AI_policy'>
                    {trans('beatmapsets.show.ai_warning.policy_link')}
                  </a>
                ),
              }}
              pattern={trans('beatmapsets.show.ai_warning.details')}
            />
          </div>

          <div className='ai-warning__row ai-warning__row--buttons'>
            <button
              className='ai-warning__button ai-warning__button--show'
              onClick={this.props.onClose}
              type='button'
            >
              {trans('beatmapsets.show.ai_warning.buttons.show')}
            </button>

            {core.currentUser != null &&
              <button
                className='ai-warning__button ai-warning__button--show'
                onClick={this.disableWarning}
                type='button'
              >
                {trans('beatmapsets.show.ai_warning.buttons.disable')}
              </button>
            }

            <a className='ai-warning__button' href={route('beatmapsets.index')}>
              {trans('beatmapsets.show.ai_warning.buttons.listing')}
            </a>
          </div>
        </div>
      </div>
    );
  }

  private readonly disableWarning = () => {
    core.userPreferences.set('beatmapset_show_ai', true);
    this.props.onClose();
  };
}
