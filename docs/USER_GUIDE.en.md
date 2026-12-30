# Platform user guide

[Русский](USER_GUIDE.md) · English

## Sign-in and account

- Choose **About Platform** on the plans page or go to `/platform`. Explore team tasks, meetings and, when Education is enabled, lessons without signing in. Choose **Get started** to register or **Sign in** to use an existing account.
- Sign in to **Platform** at `/login`. Platform creates your personal workspace the first time you sign in with your verified personal account. An ordinary account gives you Drive, chat, notifications and settings without a subscription or administrator privileges.
- Choose a section from the shared menu. Select your avatar for your profile, settings or sign-out. A direct Drive link takes you to your files. If you have to sign in, you return to your files afterwards. On a computer, the Drive header shows the file count and size. The Notifications header shows the unread count. On a phone, these details appear next to the page controls.
- Open **My account → Personal details** from your avatar. Choose a display name or enter your given and family names. You can save an avatar separately. Until you add a name, your own menu shows your email address. Other participants do not see your email in place of a name.
- The **Cabinet** lists commercial accounts you belong to. Your role determines which subscriptions, members and payments you can manage. Organization members also see the modules they can use, such as a classroom. Changing organizations changes the available data.
- After payment, wait for the return page to show the status. If the payment is still processing, check it in your account before paying again. When a return link has no payment ID, use your account’s payment history.
- If you received separate organization credentials, choose the organization option on the sign-in page. Matching email addresses do not merge two accounts.
- When the second factor prompt appears, type or paste all six digits immediately. Verification starts automatically. To use a recovery code, follow the link, enter the code and confirm.
- Confirm your identity when you open **Security**. If you forgot your password, use the recovery link in the dialog. Closing the dialog takes you out of the protected section.
- For a second factor, connect Google Authenticator or another TOTP app and save your recovery codes.
- For passwordless sign-in, open **Security → Passkeys → Add a passkey** and follow the device prompts. A passkey belongs to the account that enrolled it. A second factor may still be required.
- If you have operator permissions, open the operator console from the shared menu. Sensitive actions may require confirmation. The customer and operator areas of the same account share passkeys.
- If your cabinet opens but Drive, chat and notifications are temporarily unavailable, select **Retry**. Platform checks your current session again. You do not need another account for Drive.

## Language, theme, and colors

1. Open **Settings → Appearance**. Under **Theme and language**, pick a language and the light, dark, or system theme.
2. Select a palette preset. **Full palette** sets the hue of the entire interface, while **Accent + background** lets you select those colors separately. The color field accepts HEX, RGB, or HSL, such as `#7C3AED`, `rgb(124, 58, 237)`, or `hsl(262 83% 58%)`. Select the swatch to open the editor.
3. **Surface contrast** adjusts the difference between the background and cards. Use **Sizes and spacing** to adjust font size, density, and corner rounding. **Spacing and buttons → Space between sections** adjusts the gap between cards independently of field sizes.

Palette and appearance settings stay in the current browser. **Reset colors** restores the accent and background of the selected preset. **Reset all settings** restores the appearance defaults, system theme, and device language. Reset buttons are visible only when the corresponding defaults have changed.

In **Keyboard shortcuts**, select a shortcut and enter a new one. Press `Esc` or click outside the button to cancel. Hover over an icon or reach it with `Tab` to read its tooltip.

Open **Interface settings → Bottom navigation** to choose one to five pages for your phone. Remove a page with the cross, then select **Add a page**. Drag the handle on the left or focus it and press `Alt+↑` or `Alt+↓` to reorder pages. Swipes follow the same order. The circular arrow restores the defaults. This browser saves the selection separately for each user and workspace. The full menu still lists all available pages. If you have no pinned pages, the learning workspace suggests shortcuts for your role. Pinned pages keep their order across sections while you have access.

You can set the browser language and the account language separately. Under **My account → Account settings**, select **Preferred language** and **Account time zone**, then save. Core uses the account language for background email. An explicit interface language choice in the browser takes precedence on this device. Names, messages and user-created titles stay in their original language.

## Notifications and page navigation

Select the bell to see recent notifications. The list opens beneath the button on desktop and from the bottom on mobile. Mark a notification as read or select **All notifications**. Click outside the panel or press `Esc` to close it. If the service is temporarily unavailable, the button explains why. On the notifications page, select **Retry**.

At the bottom of **All notifications**, find **Web Push Delivery**. Select **Enable here** and allow notifications in the browser. If you have already denied them, change the site's permissions in the browser first. **Disable here** applies to the current browser. To stop delivery on another computer or phone, find it in the device list and select **Revoke push for this device**.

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

### Homework from a lesson

Open the lesson menu and choose **Create homework for lesson**. The form fills in the topic, group and lesson date in the organization's time zone. You can edit the title straight away. Wait for the group and lesson checks, enter instructions and save the draft. Review recipients before publishing.

Choose the lesson again if you change the date or group. If the lesson fails to load, retry or choose **Unlink lesson**. The form keeps the text you entered.

You can attach up to 20 files to an assignment and up to 20 to each answer draft. Each file must be nonempty and no larger than 10 MiB. If an upload is rejected, check the size and [file format](architecture/EDUCATION_BACKEND.en.md). Renaming the extension does not change the file contents.

### Grading and publishing results

Submitted work may still be awaiting review. Completing an attempt alone does not release scores to the student or parent. In the attempt details, the reviewer selects **Publish results**. The exercise settings determine whether students can see the correct answers.

To revise a published score privately, select **Unpublish results** first. Publish the result again after review. If someone has already changed the score, open the current version and check the changes before saving.

### Classroom computers

With device management permission, open **Devices** and select a computer. The device view shows connectivity and available actions. When you lose access to a student, the student's name and sessions disappear from the history. An open session still occupies the computer. End it or retry recovery if the action is available. You can assign another student once the session closes.

When adding or editing a computer, open **Classroom**. Enter part of the name or select **Load more** for the next page. Select **No classroom** and save to remove the assignment. In the computer list, **All classrooms** clears only the search filter. Use **Manage classrooms** to add, rename or archive a classroom.

### Membership, attendance, and gradebooks

1. Go to **People → Groups**, open a group, and select **Members**. The student's menu lets you add them to another group, transfer them, or remove them from this group. Use the group menu for group actions such as renaming.
2. In **Attendance**, pick a date and lesson. Select a student's attendance mark and pick a status. If you have edit access, the change is saved immediately.
3. In the **Gradebook**, open a student's result to read its status and comment. Open the lesson results to edit it. Transfers, removals, and archiving do not erase completed lesson history.

## Import questions

In the assessment editor open **Import from question bank → Import JSON → Download example**. Replace the sample in the `items` array with your questions. Select a JSON file up to 1 MB with 1–200 questions, check the count and select **Import**.

If a question is invalid the entire batch is rejected. Correct the indicated question and choose the file again. If the response was lost you can safely submit the same file again. The bank skips exact duplicates of your questions in this organization, including archived ones. After import, choose the questions to add to your assessment.

## Typing trainer

Open the typing trainer from **Activities** or from an assigned exercise. In free practice, choose **Zen** to type your own text at your own pace. Select **Submit** when you finish. **Focus** turns the settings bar gray while you type. Hover over the bar or use Tab to return to it in full color. In an assigned exercise, the teacher sets the options and you cannot change them during the attempt.

Wait for the result to save to see your speed, accuracy and chart. Each completed attempt is stored separately. Passing a words or quotes exercise with verified speed and at least 20 correctly typed characters can earn practice points. Administrators configure points under **Modules → Activity → Typing incentive**.

## Search, chats, notifications, and files

- Open **Spotlight** with the magnifier in the header or your configured shortcut. The default is `Ctrl+K` on Windows and Linux and `⌘K` on macOS. Type a name or command to see results you are allowed to access.
- In **Search**, choose the current organization or all available organizations. Open a file, student document or device card in the organization shown in the result. If access has been revoked, choose another result. In **Operations**, check status, load the next page of history, cancel eligible operations or retry a deferred action.
- In **Chats**, use the paperclip to send a file or record a voice or video message. Open **…** on a message to react, reply, download an attachment or see other available actions. You can also right-click or long-press the message. Select an attachment name to preview it. Open **…** in the chat header to see participants and conversation settings.
- If a teacher works with more than one of your children, select the row with the right child’s name when starting a chat.
- Select the bell to see recent **Notifications**. Select **All notifications** to open the history, filters, archive, and delivery settings.
- **Billing notifications** are available when connected to Commercial. Select your organization in Core, copy your address from notification settings, and share it privately with the Commercial account owner. The owner opens **Billing notifications** in Billing, verifies their identity, and chooses **… → Assign recipient** for the installation. Refresh your Core panel and select **Confirm receipt**. You can withdraw consent there. The owner can remove the assignment from the installation menu.
- In **Drive**, create folders and upload or move files. Empty folders are saved. To delete a folder, empty it first. Select a file name to preview it. You can restore deleted files from **Trash**.

[Project tour](PROJECT_GUIDE.en.md) · [Administrator and developer documentation](README.en.md)
