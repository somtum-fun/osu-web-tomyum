// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

import BlockButton from 'components/block-button';
import PopupMenu from 'components/popup-menu';
import { ReportReportable } from 'components/report-reportable';
import UserExtendedJson from 'interfaces/user-extended-json';
import core from 'osu-core-singleton';
import * as React from 'react';
import { trans } from 'utils/lang';
import { giftSupporterTagUrl } from 'utils/url';

interface Props {
  user: UserExtendedJson;
}

function hasStaffUrls(user: UserExtendedJson) {
  return user.tomyum_staff_urls != null
    && (user.tomyum_staff_urls.admin != null || user.tomyum_staff_urls.gmt != null);
}

export function showExtraMenu(user: UserExtendedJson) {
  const showUserOptions = !user.is_bot && core.currentUser != null && core.currentUser.id !== user.id;
  return showUserOptions || hasStaffUrls(user);
}

export default function ExtraMenu(props: Props) {
  const showUserOptions = !props.user.is_bot && core.currentUser != null && core.currentUser.id !== props.user.id;
  const staffUrls = props.user.tomyum_staff_urls;

  return (
    <div
      className='btn-circle btn-circle--page-toggle btn-circle--page-toggle-detail'
      title={trans('common.buttons.show_more_options')}
    >
      <PopupMenu>
        {(state) => (
          <div className='simple-menu'>
            {showUserOptions && (
              <>
                <a
                  className='simple-menu__item'
                  href={giftSupporterTagUrl(props.user)}
                  onClick={state.dismiss}
                >
                  <span className='fas fa-gift' />
                  {` ${trans('users.card.gift_supporter')}`}
                </a>

                <BlockButton
                  modifiers='inline'
                  onClick={state.dismiss}
                  userId={props.user.id}
                  wrapperClass='simple-menu__item'
                />
                <ReportReportable
                  className='simple-menu__item'
                  icon
                  onFormOpen={state.dismiss}
                  reportableId={props.user.id.toString()}
                  reportableType='user'
                  user={props.user}
                />
              </>
            )}

            {staffUrls?.admin != null && (
              <a
                className='simple-menu__item'
                href={staffUrls.admin}
                onClick={state.dismiss}
              >
                <span className='fas fa-user-shield' />
                {' Admin panel'}
              </a>
            )}

            {staffUrls?.gmt != null && (
              <a
                className='simple-menu__item'
                href={staffUrls.gmt}
                onClick={state.dismiss}
              >
                <span className='fas fa-gavel' />
                {' GMT panel'}
              </a>
            )}
          </div>
        )}
      </PopupMenu>
    </div>
  );
}
