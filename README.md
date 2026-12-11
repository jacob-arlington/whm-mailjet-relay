# Mailjet Relay for WHM

A root-only WHM plugin for routing outbound Exim mail through Mailjet, one cPanel sending domain at a time. It supports a staged migration from SMTP2GO and keeps other domains on their existing routes. New cPanel domains appear automatically and start disabled.

## Requirements

- A Linux cPanel & WHM server with Exim and root access. This build targets an existing SMTP2GO WHM integration with the standard SMTP2GO configuration markers and lookup file. Use a disposable server or staging VM before production installation.
- WHM's bundled PHP 8+ with curl, POSIX, and session support, Python 3, and outgoing HTTPS and SMTP port 587.
- A Mailjet account with an SMTP API key and secret, and access to the authoritative DNS for each sending domain.
- The pre-build hook path must be free. If a server already uses that hook, integrate and test the logic with the existing hook before deploying.

## Install

Clone this repository to a root-owned directory on the WHM server, review the code, and run:

```sh
sudo bash install.sh
```

The installer previews the Exim configuration, saves private backups, registers the plugin in WHM, and restarts Exim. It installs an empty routing map. The pre-build hook keeps the Mailjet router ahead of the SMTP2GO routers when SMTP2GO rebuilds its rules, and keeps SMTP2GO credentials out of Mailjet authentication.

## Configure your first domain

1. In **WHM → Plugins → Mailjet Relay**, expand **Credentials** and use **Test and save**. Store the secret with your server administrator. The plugin keeps credentials in a protected local lookup used by Exim.
2. Expand the pilot domain and click **Check setup status**. The plugin checks the installed Exim components and reads the domain's current status from Mailjet.
3. Use **Add domain to Mailjet** when prompted. It registers the entire sending domain under the saved API key.
4. Publish the ownership TXT, SPF, and DKIM records at the authoritative DNS provider. Keep a single SPF record and preserve any existing providers needed during the migration. For supported Cloudflare domains, **Open Mailjet automatic DNS setup** opens the selected sender's Mailjet page. Availability of the sign-in and approval flow is controlled by Mailjet. The values in WHM can also be entered manually.
5. Click **Check DNS**, then **Activate in Mailjet** when the DNS checks are ready. SPF and DKIM results come from Mailjet. The DMARC indicator shows whether a domain-level policy is published. A published DMARC policy is independent of the DMARC result on an individual message.
6. Click **Enable Mailjet routing**. WHM checks Exim's effective route for enabled domains.
7. After routing is active, enter an external recipient and click **Send test email**. WHM checks the actual recipient's route before submitting the message to Exim. The test uses `postmaster@your-domain` and displays its message ID. Confirm arrival and check the recipient's SPF, DKIM, and DMARC results.

The DNS results panel shows the record values and highlights missing DMARC. If no domain-level DMARC record is present, it shows the recommended starter TXT record (`v=DMARC1; p=none;`) and a shortcut to Cloudflare for Cloudflare-hosted zones. Publish the record at your DNS provider and recheck. The Mailjet-hosted automatic DNS approval is separate from this DMARC step.

Inbound email continues to follow the domain's MX records. Apps that connect directly to an upstream SMTP service need to be migrated separately.

## Reading the domain list

Search by domain or cPanel account, and use the status filter to narrow the list by routing, suspension, or mailbox availability.

- **Mailjet bypassed** means Mailjet is enabled in the plugin but Exim selected SMTP2GO for the routing probe. Review the pre-build hook and Exim configuration before using the domain in production.
- **Suspended** is the cPanel account status and applies to all of its domains.
- **No active mailboxes** excludes the default cPanel mailbox and catch-all. It is based on local mailbox accounts with login and incoming mail enabled. **External mail** means mailbox inventory is managed elsewhere.

## Verify and troubleshoot

Run a routing check without sending any email:

```sh
exim -f probe@example.com -bt postmaster@gmail.com
```

An enabled sender should select `mailjet_relay_router` and `mailjet_relay_smtp`. Check a real test message in `/var/log/exim_mainlog` for TLS, Mailjet authentication, and a successful remote SMTP response. Then confirm delivery and authentication at the recipient. If the setup stays pending, verify that the ownership TXT record is publicly visible at the correct name. For an addon or subdomain, enter the name relative to the authoritative DNS zone.

Keep credentials, DNS ownership tokens, routing state, Exim backups, logs, and customer information out of issues, pull requests, and repositories.

## Upgrade or roll back

For an existing installation, back up the live plugin and hook. Review the changes between versions and copy only the relevant source files. Do not rerun the fresh-install script over an existing installation.

For a single domain, choose **Disable Mailjet** to return it to its existing route. Retain SMTP2GO credentials and DNS authorization until you have validated the pilot and finished any rollback window.

For a full rollback immediately after installation, unregister the plugin with cPanel's `unregister_appconfig` utility, remove the Mailjet pre-build hook, restore the saved Exim configuration, and restart Exim. If other Exim changes were made after installation, remove the Mailjet-specific blocks and SMTP2GO authentication guard from the current configuration instead of restoring stale files. Rebuild and validate Exim before restarting. Keep the saved API credentials private, and remove them from the server once the installation is retired.

## References

- [cPanel Mailjet smarthost guide](https://support.cpanel.net/hc/en-us/articles/360058452373-How-to-use-Mailjet-as-a-Smarthost)
- [Mailjet sender registration](https://dev.mailjet.com/docs/email-api/senders-domains/create-sender)
- [Mailjet automatic DNS setup](https://documentation.mailjet.com/hc/en-us/articles/46158602367003-Automatic-Domain-Validation-with-Entri)
