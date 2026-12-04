# Gravity Forms Sender Add-On
# Overview
A WordPress plugin that registers Sender (https://www.sender.net/) as a target of Gravity Forms submission events. Follows a similar flow to existing MailChimp Add-On.

# Sender functionality
Requires user to enter their Sender API key into an admin config screen

Uses API to get a list of groups in the account, and custom fields defined in the account; this allows the integration to match fields and choose a target group for new subscriptions

There is a testing key in a .env dir here, and the sender API docs are at api.sender.net

# user flow and UI
Basic user flow would be user installs plugin, enabling Sender config screen (a gravity forms gf_setting subview).

Subview lets user enter an API key on config screen.

For a given form, under the Settings a Sender option appears in the LHS menu bar.

Shows a list of feeds that are set up (ie single form can submit > 1 time to Sender). User creates a new feed:
- chooses a target Sender group 
- is shown a list of Sender defined fields on the LHS, and a list of possible Gravity Forms fields on the RHS. Some smarts when mapping fields to improve validation (ie email address must be an email field)

When the form is submitted, a hook sends a Sender API request to add the submitted details to a group; the result is recorded against hte form submission for auditing.

## testing
there is an api key here in a .env file for you to use.