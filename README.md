# Automatic Backups (S3 & Local)

A Pelican plugin that **backs up your game servers automatically** on a schedule you choose.

## What you can do

- **Choose what to back up**: a whole game server, only some of its folders, or any folder on the panel machine.
- **Choose where backups go**: off-site cloud storage (any S3-compatible service, such as AWS, Backblaze, MinIO or Cloudflare R2), a local copy you can restore quickly, or both.
- **Choose when it runs**: every 15 minutes, hourly, daily, weekly, monthly or a custom schedule.
- **Skip backups while a server is offline**, so you don't make copies when nothing has changed.
- **Run a backup right away** and watch its progress.
- **Do a practice run** to test your settings without uploading or deleting anything.
- **See past backups** and whether each one worked.

You'll find it under **Admin → Backup Schedules**.

## Install

You need admin access to your Pelican panel.

### Option 1: Install from a link (easiest)

1. In Pelican, open **Admin → Plugins**.
2. Click **Import from URL** and paste this link:
   ```
   https://github.com/Trollmeneerr/pelican-automatic-backups/archive/refs/heads/main.zip
   ```
3. Find the plugin in the list, click **Install**, then **Enable**.

### Option 2: Install from a zip file

1. [**Download the latest release**](https://github.com/Trollmeneerr/pelican-automatic-backups/releases/latest) and pick the `backup-scheduler-v….zip` file under **Assets**.
2. In Pelican, open **Admin → Plugins** and click **Import from File**.
3. Pick the zip you downloaded (no need to unzip it).
4. Find the plugin in the list, click **Install**, then **Enable**.

### Updating

Use the same steps with the newest version. Your settings are kept.
