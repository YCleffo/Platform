# Rules of modularity

[Русский](MODULARITY.md) · English

These rules apply to every module.

1. **The kernel is shared.** `App\Core` owns common platform services. Chat, Storage, Activity and Device Management run in the same backend application as separate modules. These modules and optional Education each own their domain entities.
2. **Modules depend on the kernel.** For example, `Education -> Core`. The kernel must work with Education disabled.
3. Each module owns its data, business rules and infrastructure adapters.
4. Access another module’s data through its public API, an application port or an event. Direct reads and writes to another module’s internal tables are prohibited.
5. Interaction between modules occurs through API/application ports or domain/integration events.
6. Replaceable external technologies are hidden behind provider interfaces or application ports if replacement is practically possible.
7. PostgreSQL is deliberately chosen as the source of truth for transactional data. Replacing the main relational DB is not considered a normal requirement.
8. Redis is temporary infrastructure, not a source of business data.
9. Technical telemetry is not recorded in the Core audit table.
10. Optional modules should be disabled or removed without disrupting Core. If Core is needed for optional integration, it declares a narrow port with nullable dependency, and the implementation provides the module. Example: `App\Core\Notification\Application\SecurityNotificationPort` and `SecurityNotificationAdapter` in Notifications; without the module, Core continues to operate without inbox notifications.

For a join within one database the data owner can expose a parameterized projection. For example, `ActivityReadProjection` defines which attempt fields are available. `AccountReadProjection` and `OrganizationMembershipProjection` define how to select accounts and members. For export and erasure, `SubjectAccountScope` includes linked archived accounts. The consuming module checks permissions and restricts the organization before sorting, counting or paging. Only fixed SQL from the owner and bound values enter the query. Core and Commercial communicate across databases through service contracts.

Core owns the workspace profile and defines the `ExternalSessionVerifier` port for single sign-in. The `PlatformRuntime/WorkspaceIdentityClient` adapter checks the originating session through the internal Commercial API. The databases and access grants remain separate. Organizations can sign in to Core with Commercial disabled. See [Authentication and authorization](AUTHENTICATION_AUTHORIZATION.en.md).

[Workspace](WORKSPACE_ARCHITECTURE.en.md) composes dashboard and search data through module providers. Each provider enforces the owning module’s access rules before counting and limiting results. Workspace manages operations, view preferences and trash.

## Conceptual dependencies

```text
Education ----\
Games ---------\
Chat ----------- > Core
Storage -------/
Search --------/

Core -X-> any optional domain module
```
