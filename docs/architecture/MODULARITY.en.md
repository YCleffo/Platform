# Rules of modularity

[Русский](MODULARITY.md) · English

These are mandatory project rules, not recommendations.

1. **Core is universal.** There are no entities such as education, games, chat, files, devices, or specific products.
2. **Dependencies are directed toward Core:** `Education -> Core`, `Games -> Core`, etc. Direction `Core -> Games` is not allowed.
3. Module possesses its own data, business rules, and infrastructure adapters.
4. Module should not directly modify internal tables of another module as a shortcut to implementation.
5. Interaction between modules occurs through API/application ports or domain/integration events.
6. Replaceable external technologies are hidden behind provider interfaces or application ports if replacement is practically possible.
7. PostgreSQL is deliberately chosen as the source of truth for transactional data. Replacing the main relational DB is not considered a normal requirement.
8. Redis is temporary infrastructure, not a source of business data.
9. Technical telemetry is not recorded in the Core audit table.
10. Optional modules should be disabled or removed without disrupting Core. If Core is needed for optional integration, it declares a narrow port with nullable dependency, and the implementation provides the module. Example: `App\Core\Notification\Application\SecurityNotificationPort` and `SecurityNotificationAdapter` in Notifications; without the module, Core continues to operate without inbox notifications.

## Conceptual dependencies

```text
Education ----\
Games ---------\
Chat ----------- > Core
Storage -------/
Search --------/

Core -X-> any optional domain module
```
