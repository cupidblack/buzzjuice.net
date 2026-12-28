# Buzzjuice Payment Gateway Bridge v18.0.0

The v18 bridge uses a durable signed browser handoff instead of a Streams-side cURL request to WordPress. The authoritative path is:

`Streams -> Wo_BZJ_PGB_Orders -> signed browser handoff -> WordPress -> native Woo order-pay -> payment -> fulfillment hooks`

The WordPress MU plugin is the engine; the shared directory contains the client protocol, core services, addons, integrations and logs.
