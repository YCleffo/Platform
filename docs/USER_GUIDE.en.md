# Platform user guide

[Русский](USER_GUIDE.md) · English

## Sign-in and account

- Use a **Core** account for Drive, Workspace, and Education. Open the module catalog in the header. Select an available organization context to work with its data.
- Use the **Commercial customer portal** for subscriptions and billing. An owner or administrator can manage members, plans, and payments. Open **Compare plans** and pick two plans to see prices and features side by side.
- If sign-in asks for a second factor, enter a code from your authenticator app or use a saved recovery code. Manage your password, MFA, sessions, and passkeys in your account security settings.
- Confirm your identity when you open **Security**. If you forgot your password, use the recovery link in the dialog. Closing the dialog takes you out of the protected section.
- For a second factor, connect Google Authenticator or another TOTP app and save your recovery codes.
- To sign in without typing a password, open **Passkeys** → **Add a passkey** in your security settings and follow the device prompts. Choose **Sign in with a passkey** on the Core, Education or Commercial customer sign-in form. Register a separate passkey for your Commercial account. If two-factor verification is enabled, enter your code after using your passkey.

- Open **Operator session security** in the operator console to add, rename or remove a passkey. On `/operator`, select **Sign in with a passkey**. The operator and customer workspaces share passkeys for the same Commercial account. Removing a passkey removes it from both.

## Language, theme, and colors

1. Open **Settings → Appearance**. Under **Theme and language**, pick a language and the light, dark, or system theme.
2. Select a palette preset. **Unified palette** sets the hue of the entire interface, while **Accent and background** lets you select those colors separately. The color field accepts HEX, RGB, or HSL, such as `#7C3AED`, `rgb(124, 58, 237)`, or `hsl(262 83% 58%)`. Select the swatch to open the editor.
3. **Surface contrast** adjusts the difference between the background and cards. Use **Sizes and spacing** to adjust font size, density, and corner rounding. **Spacing and buttons → Space between sections** adjusts the gap between cards independently of field sizes.

Palette and appearance settings stay in the current browser. **Reset colors** restores the accent and background of the selected preset. **Reset all settings** restores the appearance defaults, system theme, and device language. Reset buttons are visible only when the corresponding defaults have changed.

In **Keyboard shortcuts**, select a shortcut and enter a new one. Press `Esc` or click outside the button to cancel. Hover over an icon or reach it with `Tab` to read its tooltip.

Open **Interface settings → Bottom navigation** to choose one to five pages for your phone. Remove a page with the cross, then select **Add a page**. Drag the handle on the left or focus it and press `Alt+↑` or `Alt+↓` to reorder pages. Swipes follow the same order. The circular arrow restores the defaults. This browser saves the selection separately for each user and workspace. The full menu still lists all available pages.

## Notifications and page navigation

Select the bell to see recent notifications. The list opens beneath the button on desktop and from the bottom on mobile. Mark a notification as read or select **All notifications**. Click outside the panel or press `Esc` to close it.

File processing notifications show the current file name. Open **All notifications** to read long names in full. If the file moves to the trash or you lose access, only the processing result remains.

If an image, video or audio file uploaded successfully but processing failed, open **Drive**. Select **Retry processing** from the **…** menu next to the file. You can keep the original upload.

The arrows next to the page counter switch pages immediately. Select the counter to enter a page number. The arrows beside the field and the `↑` and `↓` keys adjust the number before you confirm with **Go** or `Enter`. Lists with three or more pages also offer **First page** and **Last page** for direct navigation.

When all records fit on a single page, the arrows and counter disappear. The page size selector stays available if a smaller size can split the list into multiple pages.

## Audit log

Enter an action code and press `Enter` or select the search icon. Open **…** to filter by outcome or, in Core, by the account that initiated the action. Select **Apply filters**. Press `Esc` to close the panel and keep the filters. To see all events again, open **…** and select **Reset**.

## Education workspace

Open **Education**, then pick an organization and role. On desktop, select the arrow at the top to collapse the sidebar. Sections are still accessible by icon.

- **Teachers** manage schedules, groups, attendance, teaching material, and results. To view lessons, open Calendar, choose a period, and select a date if needed.
- **Students** use their workspace for the diary, materials, assignments, and exercises. Activate access with an invitation. In **Progress**, filter the attempt history by typing to see your personal best, speed, accuracy and mistakes.
- **Parents** activate access with an invitation and can follow available lessons, assignments, and the child's progress. If more than one child is linked, select the relevant child in the workspace.

### Membership, attendance, and gradebooks

1. Go to **People → Groups**, open a group, and select **Members**. The student's menu lets you add them to another group, transfer them, or remove them from this group. Use the group menu for group actions such as renaming.
2. In **Attendance**, pick a date and lesson. Select a student's attendance mark and pick a status. If you have edit access, the change is saved immediately.
3. In the **Gradebook**, open a student's result to read its status and comment. Open the lesson results to edit it. Transfers, removals, and archiving do not erase completed lesson history.

## Import questions

In the assessment editor open **Import from question bank → Import JSON → Download example**. Replace the sample in the `items` array with your questions. Select a JSON file up to 1 MB with 1–200 questions, check the count and select **Import**.

If a question is invalid the entire batch is rejected. Correct the indicated question and choose the file again. If the response was lost you can safely submit the same file again. The bank skips exact duplicates of your questions in this organization, including archived ones. After import, choose the questions to add to your assessment.

## Typing trainer

Open the trainer from **Activities** or from an assigned exercise. Wait for the result to save to see speed, accuracy, and the chart. Each completed attempt is stored separately. In Core admin, **Settings → System settings → Typing incentive** controls the reward for an eligible attempt. These are practice points, not money.

## Search, chats, notifications, and files

- Open **Spotlight** with the magnifier in the header or your configured shortcut. The default is `Ctrl+K` on Windows and Linux and `⌘K` on macOS. Type a name or command to see results you are allowed to access.
- In **Chats**, use the paperclip to send a file or record a voice or video message. Open **…** on a message to react, reply, download an attachment or see other available actions. You can also right-click or long-press the message. Select an attachment name to preview it. Open **…** in the chat header to see participants and conversation settings.
- Select the bell to see recent **Notifications**. Select **All notifications** to open the history, filters, archive, and delivery settings.
- **Billing notifications** are available when connected to Commercial. Select your organization in Core, copy your address from notification settings, and share it privately with the Commercial account owner. The owner opens **Billing notifications** in Billing, verifies their identity, and chooses **… → Assign recipient** for the installation. Refresh your Core panel and select **Confirm receipt**. You can withdraw consent there. The owner can remove the assignment from the installation menu.
- Use **Drive** to upload and move files, review versions, and manage sharing where permitted. Images, documents, audio, and video open in the preview. Use **Trash** to restore deleted items.

[Project tour](PROJECT_GUIDE.en.md) · [Administrator and developer documentation](README.en.md)
