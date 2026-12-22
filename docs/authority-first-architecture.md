# Authority-First Architecture — dARK Dashboard

The local registry links authorities and NAANs through a unique pair of IDs
in `authority_naan`. Admin API supplies current permissions and balances.
Neither the stored balance nor a local link proves the current on-chain state.

```mermaid
classDiagram
    direction LR

    class Authority {
        <<Entity>>
        +UUID id
        +String name
        +String responsible
        +String email
        +String phone
        +String client_public_key
        +String wallet_address
        +Decimal balance
        +String status
        +DateTime created_at
        +DateTime updated_at
    }

    class Naan {
        <<Entity>>
        +BigInt id
        +String naan
        +String organization_name
        +String organization_acronym
        +String target_url_template
        +String contact_name
        +String contact_email
        +String status
        +DateTime registered_at
        +DateTime created_at
        +DateTime updated_at
    }

    class AuthorityNaan {
        <<Pivot>>
        +UUID authority_id
        +BigInt naan_id
        +DateTime created_at
        +DateTime updated_at
    }

    Authority "1" --> "*" AuthorityNaan : has many
    Naan "1" --> "*" AuthorityNaan : has many
    Authority "*" --> "*" Naan : through AuthorityNaan
```
