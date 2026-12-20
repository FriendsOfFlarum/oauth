import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import mq from 'mithril-query';
import m from 'mithril';
import app from 'flarum/forum/app';
import LogInButtons from 'flarum/forum/components/LogInButtons';
import type User from 'flarum/common/models/User';
import { extend } from '../../../src/forum';
import LinkStatus from '../../../src/forum/components/LinkStatus';
import type LinkedAccount from '../../../src/forum/models/LinkedAccount';

const LABEL = 'Log in with Example';

beforeAll(() => {
  bootstrapForum();
  app.bootExtensions({ 'fof-oauth': { extend } });
  app.boot();
  app.translator.addTranslations({
    'fof-oauth.forum.log_in.with_github_button': 'Log In with GitHub',
    'fof-oauth.forum.providers.github': 'GitHub',
  });
});

function setForum(label: string | null, onlyIcons = false) {
  app.forum.pushAttributes({
    'fof-oauth': [{ name: 'github', icon: 'fab fa-github', priority: 0, label }],
    'fof-oauth.only_icons': onlyIcons,
  });
}

function logInButtons() {
  return mq(m('div', new LogInButtons().items().toArray()));
}

function linkButton(label: string | null) {
  const user = app.store.pushPayload<User>({ data: { type: 'users', id: '2', attributes: { username: 'member' } } } as any);
  const provider = app.store.pushPayload<LinkedAccount>({
    data: { type: 'linked-accounts', id: '2-github', attributes: { name: 'github', icon: 'fab fa-github', linked: false, orphaned: false, label } },
  } as any);

  return mq(LinkStatus as any, { provider, user });
}

describe('log in button', () => {
  test('uses the translation when the provider has no label', () => {
    setForum(null);
    expect(logInButtons().first('.LogInButton--github').textContent).toContain('Log In with GitHub');
  });

  test("uses the provider's label when it has one", () => {
    setForum(LABEL);
    const text = logInButtons().first('.LogInButton--github').textContent;

    expect(text).toContain(LABEL);
    expect(text).not.toContain('GitHub');
  });

  test("shows the provider's label in the tooltip of the icons-only layout", () => {
    setForum(LABEL, true);
    expect(logInButtons()).toHaveElementAttr('.LogInButton--github.Button--icon', 'aria-label', LABEL);
  });
});

describe('link button under Linked accounts', () => {
  test('uses the translation when the provider has no label', () => {
    expect(linkButton(null).first('.LogInButton--github').textContent).toContain('Log In with GitHub');
  });

  test("uses the provider's label when it has one", () => {
    const text = linkButton(LABEL).first('.LogInButton--github').textContent;

    expect(text).toContain(LABEL);
    expect(text).not.toContain('GitHub');
  });
});
