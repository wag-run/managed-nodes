# Managed nodes for wag.run

GitHub and Google nodes for [wag.run](https://github.com/wag-run/wag-run), maintained by the wag.run project. They ship with wag.run as an approved package, in two groups, and are on for every organization:

| Group | Triggers | Actions | Credential types |
|---|---|---|---|
| GitHub | New tag, New release, Actions run failed, New issue, New pull request, Pull request merged, Label added | Create issue, Comment on issue or PR, Create release, Run Actions workflow | GitHub, GitHub personal access token, GitHub App |
| Google | New row in sheet | Read rows from sheet, Add row to sheet, Update row in sheet, Send email | Google |

To connect GitHub and Google accounts in one click, an administrator sets up the install's OAuth apps: see [Connecting GitHub and Google](https://github.com/wag-run/wag-run/blob/main/docs/self-hosting.md#connecting-github-and-google).

## GitHub

These nodes work on a GitHub repository as a GitHub account, personal access token, or GitHub App. Each has a **GitHub connection**: a GitHub account, which you can connect right from the node with **Connect GitHub** (see [Connecting an account](https://github.com/wag-run/wag-run/blob/main/docs/workspaces.md#connecting-an-account)), or a personal access token or GitHub App (see [Other ways to connect GitHub](#other-ways-to-connect-github)), and a **Repository**, as `owner/name` or the repository's URL. A placeholder works in **Repository**, such as `{{ trigger.repository }}` after a [GitHub trigger](#triggers).

If GitHub refuses the request, the step fails with GitHub's message. Only server errors, rate limits, and request timeouts are retried.

### Actions

#### Create issue

Opens an issue. **Title** is required; **Body**, **Labels**, and **Assignees** (usernames) are optional, with labels and assignees separated by commas.

Outputs: `number`, `url`, and `id`.

#### Comment on issue or PR

Adds a **Comment** to the issue or pull request with the given **number**.

Outputs: `id` and `url`.

#### Create release

Publishes a release for **Tag**. If the tag doesn't exist yet, GitHub creates it at **Target**, a branch or commit (the default branch if empty). **Name** defaults to the tag. Turn on **Generate release notes** to have GitHub add notes from the pull requests since the last release, or **Save as a draft** or **Pre-release** as needed.

Outputs: `id`, `tag`, and `url`.

#### Run Actions workflow

Starts a GitHub Actions workflow on **Branch or tag**. **Actions workflow** is its file name, such as `deploy.yml`, and it needs a `workflow_dispatch` trigger. **Inputs** are the inputs it declares. GitHub doesn't say which run it started.

Outputs: `workflow` and `ref`.

### Triggers

Seven triggers start a workflow on a GitHub repository's events: **New tag**, **New release**, **Actions run failed**, **New issue**, **New pull request**, **Pull request merged**, and **Label added**. They're under **Triggers › Other apps › GitHub** in the palette. Each needs a **GitHub connection** that can see the repository: a GitHub account, which you can connect right from the node with **Connect GitHub** (see [Connecting an account](https://github.com/wag-run/wag-run/blob/main/docs/workspaces.md#connecting-an-account)), or a personal access token or GitHub App (see [Other ways to connect GitHub](#other-ways-to-connect-github)), and the **Repository**, as `owner/name`.

#### Polling or a webhook

**Find out about new events by** decides how wag.run hears about them:

- **Checking every few minutes** (the default): wag.run asks GitHub what's new every **Check every (minutes)**, 5 by default. It works even when GitHub can't reach your install. The first check after publishing only notes what already exists, so publishing doesn't start runs for old tags, releases, issues, or pull requests.
- **A webhook on the repository**: when you publish, wag.run adds a webhook to the repository, and GitHub sends each event as it happens. GitHub must be able to reach your install's `APP_URL`, and the connected account needs admin access to the repository. Changing the trigger, unpublishing it, or deleting the workflow removes the webhook.

Once the workflow is published, select a GitHub trigger to see in the [settings panel](https://github.com/wag-run/wag-run/blob/main/docs/editor.md#configuring-a-node) when it last checked or whether its webhook is registered, and what's wrong if it isn't working. Runs it starts show **Another app** as their trigger.

#### New tag

Fires when a tag is pushed. Polling reads every tag in the repository, up to 5,000, because GitHub doesn't list them newest first.

| Placeholder | What it holds |
|---|---|
| `trigger.tag` | The tag's name, such as `v1.2.0` |
| `trigger.sha` | The commit it points to |
| `trigger.repository` | `owner/name` |
| `trigger.url` | The tag on GitHub |

#### New release

Fires when a release is published. Drafts don't count until they're published. Turn off **Include pre-releases** to skip pre-releases.

| Placeholder | What it holds |
|---|---|
| `trigger.tag`, `trigger.name` | The release's tag and title |
| `trigger.body` | The release notes |
| `trigger.url` | The release on GitHub |
| `trigger.prerelease` | Whether it's a pre-release |
| `trigger.author` | Who published it |
| `trigger.published_at` | When it was published |
| `trigger.repository` | `owner/name` |

#### Actions run failed

Fires when a GitHub Actions run fails. Set **Actions workflow** (its name, such as `CI`, or its file name, such as `ci.yml`) or **Branch** to only hear about some runs.

| Placeholder | What it holds |
|---|---|
| `trigger.id`, `trigger.run_number` | The run's ID and number |
| `trigger.workflow` | The Actions workflow's name |
| `trigger.branch`, `trigger.sha` | The branch and commit it ran on |
| `trigger.event` | What started the run, such as `push` |
| `trigger.actor` | Who started it |
| `trigger.url` | The run on GitHub |
| `trigger.repository` | `owner/name` |

#### New issue

Fires when an issue is opened. Pull requests don't count, though GitHub lists them with the issues. Polling looks at the newest 50 issues, so an issue opened and then closed between two checks still starts a run.

| Placeholder | What it holds |
|---|---|
| `trigger.number` | The issue's number |
| `trigger.title`, `trigger.body` | The issue's title and description |
| `trigger.url` | The issue on GitHub |
| `trigger.author` | Who opened it |
| `trigger.labels` | The names of its labels, as a list |
| `trigger.state` | `open` or `closed` |
| `trigger.created_at` | When it was opened |
| `trigger.repository` | `owner/name` |

#### New pull request

Fires when a pull request is opened. Polling looks at the newest 50 pull requests.

| Placeholder | What it holds |
|---|---|
| `trigger.number` | The pull request's number |
| `trigger.title`, `trigger.body` | The pull request's title and description |
| `trigger.url` | The pull request on GitHub |
| `trigger.author` | Who opened it |
| `trigger.labels` | The names of its labels, as a list |
| `trigger.state` | `open` or `closed` |
| `trigger.draft` | Whether it's a draft |
| `trigger.head_branch`, `trigger.base_branch` | The branch with the changes, and the branch they merge into |
| `trigger.created_at` | When it was opened |
| `trigger.repository` | `owner/name` |

#### Pull request merged

Fires when a pull request is merged. A pull request closed without merging doesn't count. It gives the same placeholders as [New pull request](#new-pull-request), plus:

| Placeholder | What it holds |
|---|---|
| `trigger.merged_at` | When it was merged |
| `trigger.merged_by` | Who merged it |

Polling looks at the 50 most recently updated closed pull requests, and asks GitHub once for each new merged one to find who merged it.

#### Label added

Fires when a label is added to an issue or a pull request. Set **Label** to only hear about one label, such as `urgent`, ignoring case. Leave it empty for any label. Polling reads the repository's issue events, so it hears about the newest 100 events at each check.

| Placeholder | What it holds |
|---|---|
| `trigger.label` | The label that was added |
| `trigger.item_type` | `issue` or `pull_request` |
| `trigger.number`, `trigger.title`, `trigger.url` | The issue or pull request |
| `trigger.labels` | The names of all its labels now, as a list |
| `trigger.labeled_by` | Who added the label |
| `trigger.repository` | `owner/name` |

A workflow that a GitHub trigger starts, and that changes the same repository, can start itself again, for example by creating a tag. Each workflow can start only so many [runs a minute](https://github.com/wag-run/wag-run/blob/main/docs/runs.md#runs-per-minute), but check that its actions can't fire its own trigger.

### Other ways to connect GitHub

Every GitHub node takes any of three kinds of GitHub setting, listed together under the node's **GitHub connection**:

- **GitHub**: an account connected through OAuth, as above. The nodes act as the person who connected.
- **GitHub personal access token**: the nodes act as the person who made the token, with the access it gives. Make one under your avatar → **Settings → Developer settings → Personal access tokens**. It stops working when it expires, so set a reminder to replace it.
- **GitHub App**: the nodes act as the app, not a person, so the setting keeps working when people leave. It reaches only the repositories you install it on, with the permissions you give it.

#### Using a GitHub App

1. Create the app under your organization's **Settings → Developer settings → GitHub Apps → New GitHub App** (or under your own account's developer settings). Turn off **Webhook → Active**: wag.run doesn't need the app's own webhook.
2. Under **Repository permissions**, give it what the workflows need: **Contents**, **Issues**, and **Pull requests** (read and write) for the actions and the issue and pull request triggers, **Actions** (read and write) to run and watch Actions workflows, and **Webhooks** (read and write) for GitHub triggers that register a webhook.
3. Create the app. On its settings page, copy the **App ID** (or the **Client ID**, which works too), and under **Private keys** choose **Generate a private key**. Your browser downloads a `.pem` file.
4. Choose **Install App**, install it on your account or organization, and pick the repositories. The installation's settings page address ends in its **Installation ID**, such as `12345678` in `github.com/organizations/acme/settings/installations/12345678`.
5. In wag.run, choose **Add credential → GitHub App**, enter the App ID and installation ID, and paste the whole `.pem` file, including its `BEGIN` and `END` lines, into **Private key**.

wag.run uses the private key to ask GitHub for an installation token, which lasts an hour, and asks for a new one shortly before it expires.

Admins manage credentials. Others in the workspace see only their names and types. Admins can reveal a secret field, and each reveal is recorded in the audit log.

If you delete a credential, workflows that use it fail until it's replaced.

## Google

These nodes work with a sheet of a Google Sheets spreadsheet, or send email through Gmail, as a connected Google account. Connect one right from the node with **Connect Google** (see [Connecting an account](https://github.com/wag-run/wag-run/blob/main/docs/workspaces.md#connecting-an-account)). Each Sheets node has these settings:

| Setting | What it does |
|---|---|
| **Google account** | The connected Google account to use |
| **Spreadsheet** | The spreadsheet's URL or ID |
| **Sheet** | The sheet's name, `Sheet1` by default |

A column is named by its header in the sheet's first row, such as `Email`, or by its letter, such as `C`. A header matches ignoring case.

If Google refuses the request, the step fails with its message. Only server errors, rate limits, and request timeouts are retried.

### Actions

#### Read rows from sheet

Reads a sheet's rows as a list, for a [For loop](https://github.com/wag-run/wag-run/blob/main/docs/actions.md#for-loop) or a [Filter](https://github.com/wag-run/wag-run/blob/main/docs/actions.md#filter). Each row has its number in the sheet as `row`, and its values by header as `value`:

```json
[
  { "row": 2, "value": { "Email": "ada@example.com", "Status": "" } },
  { "row": 3, "value": { "Email": "grace@example.com", "Status": "sent" } }
]
```

Inside a For loop over the rows, `{{ item.value.Email }}` is the row's email and `{{ item.row }}` its number. Use `item.value['First name']` for a header with a space.

Empty rows are left out. Numbers and true/false values come as such, and dates as the sheet shows them. A column without a header is named by its letter, and a repeated header gets its letter added, such as `Total (D)`.

| Setting | What it does |
|---|---|
| **Cells** | Only these cells, such as `A:D` or `A1:D100`. Leave it empty for the whole sheet. |
| **First row is headers** | On by default. Turned off, values are named by column letter, and the first row is a row like the others. |
| **Only rows where column** and **Equals** | Keep only the rows whose value in that column is exactly this, ignoring spaces at the ends, such as an order's ID or a person's email. With **Equals** empty, it keeps the rows where that column is empty, such as rows with no status yet. Leave the column empty to read every row. |

It reads at most 10,000 rows. Narrow a bigger sheet with **Cells** or **Only rows where column**.

Outputs: `rows`, `count`, and `headers`, each column's name.

#### Add row to sheet

Adds a row after the last one in the sheet. **Values** holds one value per column, starting from the first. Values are entered as if typed, so numbers and dates are recognised.

Outputs: `range`, the cells it wrote, such as `'Orders'!A5:C5`, and `rows`.

#### Update row in sheet

Changes cells in one row of the sheet, such as writing a status back to the row a run came from. **Find the row by** is either:

- **Its row number**: **Row number**, such as `{{ item.row }}` inside a For loop over [Read rows from sheet](#read-rows-from-sheet), or `{{ trigger.row }}` from [New row in sheet](#new-row-in-sheet).
- **A value in a column**: **Where column** and **Equals** find the row, such as the row whose `Order` is `{{ trigger.order_id }}`. Every row that matches is changed, and when none does, nothing is and the step still succeeds with `rows` at 0.

**New values** pairs a column with the value to put in it, such as `Status` and `sent`. Columns left out keep their values. Values are entered as if typed.

Outputs: `rows`, how many rows changed, and `row_numbers`.

#### Send email

Sends an email from the connected Google account through Gmail, so it comes from that account's address and is kept in its Sent folder. It has no spreadsheet or sheet. Its settings are like the core [Send email](https://github.com/wag-run/wag-run/blob/main/docs/actions.md#send-email)'s:

| Setting | What it does |
|---|---|
| **Google account** | The connected Google account to send from |
| **To** | Required. Separate several addresses with commas. An address can have a name, such as `Ada Lovelace <ada@example.com>`. |
| **CC**, **BCC**, and **Reply to** | Optional, written the same way as **To**. Other recipients don't see the BCC addresses. |
| **Subject** | Required |
| **Format** | **Plain text** or **HTML**, for the body |
| **Body** | Required |
| **Attachments** | One placeholder for a file or an array of files, such as `{{ nodes.fetch.output.file }}` |

Names and subjects in any language are sent as written. A line break in an address or the subject fails the step before anything is sent, so data from a run can't add recipients or headers.

Outputs: `id`, the Gmail message's ID, and `thread_id`, the ID of its conversation.

Sending needs the `https://www.googleapis.com/auth/gmail.send` scope, which the Google connection asks for along with the Sheets scope. An administrator sets this up once, in the Google Cloud project of the install's OAuth client:

1. Under **APIs & Services → Library**, enable the **Gmail API**.
2. Under **Google Auth Platform → Data access** (or **OAuth consent screen → Scopes**), add the `https://www.googleapis.com/auth/gmail.send` scope.

Google treats `gmail.send` as a sensitive scope. An app whose audience is **External** needs Google's verification once it's published to production, before people other than its test users can connect. An **Internal** app, only for your Google Workspace organization, doesn't.

A Google account connected before the scope was added can't send email until it's reconnected, and the step fails saying so. Reconnect it from the workspace's **Credentials** page and allow sending email at Google. Its Sheets nodes keep working in the meantime.

### Triggers

#### New row in sheet

Fires when a row is added to a sheet of a Google Sheets spreadsheet. It's under **Triggers › Other apps › Google** in the palette, and needs a **Google account**, which you can connect right from the node with **Connect Google** (see [Connecting an account](https://github.com/wag-run/wag-run/blob/main/docs/workspaces.md#connecting-an-account)), the **Spreadsheet**'s URL or ID, and the **Sheet**'s name.

Google Sheets doesn't send webhooks, so wag.run reads the sheet every **Check every (minutes)**, 5 by default, and remembers how many rows it had. Each row below those is new, and starts a run, up to 100 a check: the rest start runs at the next check. The first check after publishing only notes what's already there, so publishing doesn't start runs for old rows. Select the trigger to see in the [settings panel](https://github.com/wag-run/wag-run/blob/main/docs/editor.md#configuring-a-node) when it last checked, and what's wrong if it isn't working.

The run gets the row as [Read rows from sheet](#read-rows-from-sheet) gives it:

| Placeholder | What it holds |
|---|---|
| `trigger.row` | The row's number in the sheet |
| `trigger.value` | The row's values by the headers in the sheet's first row, such as `trigger.value.Email`, or `trigger.value['First name']` for a header with a space |

Because it counts rows, a few things are worth knowing:

- A row is new as soon as anything is in it, so a row someone is still typing in can start a run with only its first values. Add rows in one go, such as from a form or another app, or have the workflow wait or check the row first.
- Deleting rows lowers the count, so rows added in their place are new again.
- Inserting a row between others pushes the last row down, and that last row is taken for new.

A workflow that this trigger starts, and that adds a row to the same sheet with [Add row to sheet](#add-row-to-sheet), starts itself again.

## Developing

The nodes are written against wag.run's own classes, so the package is developed and tested inside a wag.run checkout. Clone it into the checkout's `packages/` folder and install it from there, as in [Developing a package locally](https://github.com/wag-run/wag-run/blob/main/docs/development.md#developing-a-package-locally). Then run its tests from the checkout's root:

```bash
php artisan test --compact packages/managed-nodes/tests
```

## License

AGPL-3.0-only, the same as wag.run.
