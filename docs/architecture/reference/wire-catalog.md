# Wire contract catalog

Find a cross-service operation by its ID, or a published event by its producer and name. Each HTTP entry links to its request schema. Each event links to the versioned envelope and payload schema. The consumer list comes from the service manifests and can include the owner itself.

The declared status is the value recorded in the owner's operation registry. Runtime access also depends on the registered handler, capability switches, caller grants and current authorization. For protocol semantics, read [HTTP operations](../integration/http.md) and [event delivery](../integration/events.md).

<!-- wire-contract-catalog -->
