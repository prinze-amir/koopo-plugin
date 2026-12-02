# Place ordering, reservations and menus

Open an existing Place and choose **Edit Ordering and Reservations** from its owner actions. The same link appears near the top of the GeoDirectory edit form. The WordPress Place editor also opens the modal. Choose a service, paste the URL supplied by the platform, and confirm that it opens the right location. Use Link settings for direct links and custom labels. Use sort order to choose the primary button. Clear a URL to remove it.

Choose **Upload** to show menu files, **Platform link** to show a link, or **None** to hide Menu. Upload multiple files together. Save to make their labels and sort order editable. An HTTPS menu URL provides a fallback under an uploaded menu.

Paste the widget issued for the merchant account. An admin can preview the saved widget and verify the restaurant before publishing. For OpenTable, confirm the account issued the snippet after September 2025. Replacing the snippet requires another check. The widget runs in a sandboxed frame with provider-scoped resource loading. Preview each provider's actual snippet before approving it.

Under **Places → Link redirects**, open each flagged listing, check the platform destination against the street address, and paste the updated canonical URL. WordPress cron checks published listing links weekly using HEAD requests and no redirect following. A 404 or 410 hides the link. Timeouts, rate limits, and ambiguous HTTP responses preserve the current status.

## Menu storage

Menu uploads use the Koopo Media Gateway and Bunny Storage. WordPress stores attachment references. Enable and synchronize Bunny Storage for images and documents. If the gateway uses separate upload and control-plane hostnames, add the public upload hostname through the koopo_place_menu_gateway_upload_hosts filter.

Owners can upload PDF, JPG, PNG and WebP files up to 20 MB each. PDFs open directly in a new tab and images display inline. Owners can export Word menus to PDF before uploading. Removing a menu row removes it from the tab. The Media Library retains its attachments.

Tier 2 affiliate fields default to empty. The koopo_place_affiliate_url filter accepts the render URL, network, reference, and platform for future approved network integrations.

## Platform marks

The platform picker and listing buttons use the app icons supplied by each publisher to the App Store.

- [DoorDash: Food, Grocery, More](https://apps.apple.com/us/app/doordash-food-grocery-more/id719972451)
- [Uber Eats: Food & Groceries](https://apps.apple.com/us/app/uber-eats-food-groceries/id1058959277)
- [Grubhub: Food Delivery](https://apps.apple.com/us/app/grubhub-food-delivery/id302920553)
- [ChowNow: Local Food Ordering](https://apps.apple.com/us/app/chownow-local-food-ordering/id1210943577)
- [Toast - Local Restaurants](https://apps.apple.com/us/app/toast-local-restaurants/id1362180579)
- [Resy](https://apps.apple.com/us/app/resy/id866163372)
- [OpenTable](https://apps.apple.com/us/app/opentable/id296581815)
- [Tock](https://apps.apple.com/us/app/tock/id1369347408)
- [SevenRooms OS](https://apps.apple.com/us/app/sevenrooms-os/id516418638)
- [Toast Tables](https://apps.apple.com/us/app/toast-tables/id1588284147)
