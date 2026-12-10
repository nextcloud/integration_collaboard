# Collaboard integration into Nextcloud

This integration lets users list their Collaboard projects, create new ones and
share public project links to Talk.

## 🔧 Configuration

### User settings

The account configuration happens in the "Connected accounts" user settings section.
There, you can choose a Collaboard server address and enter your credentials to connect to your account.

A link to the "Connected accounts" user settings section will be displayed in the widget
for users who didn't configure a Collaboard account.

### Admin settings

You can set a default Collaboard server address in the the "Connected accounts" admin settings section.

## Audit log

With the Auditing / Logging app (`admin_audit`) enabled, these actions are written to the audit log. On Nextcloud 36 and later each entry also carries its operation id.

| Operation | Logged when |
| --- | --- |
| `integration_collaboard.account.connected` | A user connects their Collaboard account via OAuth (the Collaboard user name is logged, never a token) |
| `integration_collaboard.account.disconnected` | A user disconnects their Collaboard account |
| `integration_collaboard.admin_config.updated` | An admin changes Collaboard settings (only the setting names are logged) |

## 🛠️ State of maintenance

While there are some things that could be done to further improve this app, the app is currently maintained with **limited effort**. This means:

* The main functionality works for the majority of the use cases
* We will ensure that the app will continue to work like this for future releases and we will fix bugs that we classify as 'critical'
* We will not invest further development resources ourselves in advancing the app with new features
* We do review and enthusiastically welcome community PR's

We would be more than excited if you would like to collaborate with us. We will merge pull requests for new features and fixes. We also would love to welcome co-maintainers.

If you are a customer of Nextcloud and you have a strong business case for any development of this app, we will consider your wishes for our roadmap. Please contact your account manager to talk about the possibilities.
