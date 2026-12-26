<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Social\Infrastructure\Composition\OwnerAdmission;

/** Consumer-owned PostgreSQL snapshot v1. No package schema helper or module is needed to run it.
 * Table comments are durable ownership receipts. Losing or changing them requires explicit repair.
 * Roll back additive descendants before this initial snapshot; DROP always uses RESTRICT.
 */
return new class extends Migration
{
    private const string SNAPSHOT = <<<'JSON'
{
  "format_version": 1,
  "mode": "initial_snapshot",
  "connection": "community",
  "relations": [
    "soc_group_members",
    "soc_groups",
    "soc_outbox",
    "soc_post_revisions",
    "soc_posts",
    "soc_receipts",
    "soc_surface_instances",
    "soc_tombstones",
    "sk_pk_5e70db5314bf35a476583163f4f36c77",
    "sk_idx_59db101e1aac5c50abe7c78ea5c70bec",
    "sk_pk_e13d5396aa1bbf74180be154d263d202",
    "sk_idx_375e81769e37edf40d51ced621273560",
    "sk_pk_e57db48963df81df9bd6f2e45fc1471d",
    "sk_idx_5ab549f9d43f3aeff16c234e68694874",
    "sk_idx_586f0bac63d1be583f771cc47e40e11d",
    "sk_pk_6a1ddc4b82e48c2bcc3d8c9a4ccc15a5",
    "sk_idx_64bc06190ccc34d81233c460e5898b58",
    "sk_pk_a3852624870943ebd096126d5f1405b0",
    "sk_idx_71fa8af1e9b7a30904e8358b67ba1a39",
    "sk_pk_a51b03f313c54aedcc20314cde1ee7e7",
    "sk_idx_879af4a2b15bf4486973b6c12520b1e1",
    "sk_pk_2a8e36b7d02a1e4d6410d8e349eceb81",
    "sk_idx_ea5850ec2fc23e2989ba97c23e559402",
    "sk_pk_e3363a729142779dfa28b0b722a52b93"
  ],
  "program": {
    "down": [
      "ALTER TABLE \"community\".\"soc_post_revisions\" DROP CONSTRAINT \"sk_fk_17390802f3f26e8119b4cc28ecef1d62\"",
      "ALTER TABLE \"community\".\"soc_group_members\" DROP CONSTRAINT \"sk_fk_ba168442a24b2eef6ab39221bea07ddf\"",
      "DROP TABLE \"community\".\"soc_post_revisions\" RESTRICT",
      "DROP TABLE \"community\".\"soc_posts\" RESTRICT",
      "DROP TABLE \"community\".\"soc_group_members\" RESTRICT",
      "DROP TABLE \"community\".\"soc_groups\" RESTRICT",
      "DROP TABLE \"community\".\"soc_tombstones\" RESTRICT",
      "DROP TABLE \"community\".\"soc_outbox\" RESTRICT",
      "DROP TABLE \"community\".\"soc_receipts\" RESTRICT",
      "DROP TABLE \"community\".\"soc_surface_instances\" RESTRICT"
    ],
    "tables": [
      "\"community\".\"soc_surface_instances\"",
      "\"community\".\"soc_receipts\"",
      "\"community\".\"soc_outbox\"",
      "\"community\".\"soc_tombstones\"",
      "\"community\".\"soc_groups\"",
      "\"community\".\"soc_group_members\"",
      "\"community\".\"soc_posts\"",
      "\"community\".\"soc_post_revisions\""
    ],
    "up": [
      "CREATE TABLE \"community\".\"soc_surface_instances\" (\"created_at\" timestamp(6) with time zone NOT NULL, \"deleted_at\" timestamp(6) with time zone, \"host_key\" varchar(512) COLLATE \"C\" NOT NULL, \"host_type\" varchar(96) COLLATE \"C\" NOT NULL, \"id\" uuid NOT NULL, \"incarnation\" bigint NOT NULL, \"installation\" varchar(64) COLLATE \"C\" NOT NULL, \"kind\" varchar(96) COLLATE \"C\" NOT NULL, \"lifecycle\" text NOT NULL, \"panel\" varchar(96) COLLATE \"C\" NOT NULL, \"privacy_generation\" bigint NOT NULL, \"revision\" bigint NOT NULL, \"source_generation\" bigint NOT NULL, \"updated_at\" timestamp(6) with time zone NOT NULL, CONSTRAINT \"sk_pk_2a8e36b7d02a1e4d6410d8e349eceb81\" PRIMARY KEY (\"id\"), CONSTRAINT \"sk_ck_78cd8c0f28cbe489dbe533219b61649f\" CHECK ((\"deleted_at\" IS NOT NULL) = (\"lifecycle\" IS NOT DISTINCT FROM E'deleted')), CONSTRAINT \"sk_ck_65a03dff6b85e567a282aa410676f581\" CHECK (octet_length(\"host_key\") BETWEEN 1 AND 512), CONSTRAINT \"sk_ck_5ac5099d1f7cb8f5f0c0536ce28dbf29\" CHECK (octet_length(\"host_type\") BETWEEN 1 AND 96), CONSTRAINT \"sk_ck_e7f4e276bd224f6a6df5749d32716c77\" CHECK (\"id\"::text ~ E'^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'), CONSTRAINT \"sk_ck_f799139dae877544c9abda5bbc302fe1\" CHECK (\"incarnation\" >= 1), CONSTRAINT \"sk_ck_2c901511ba09a56b792beca7e35670da\" CHECK (octet_length(\"installation\") BETWEEN 1 AND 64), CONSTRAINT \"sk_ck_ec1a1ee914978172899e835cd379d80b\" CHECK (octet_length(\"kind\") BETWEEN 1 AND 96), CONSTRAINT \"sk_ck_363c052d526bd4e6c063d7c4cbc89a96\" CHECK (\"lifecycle\" IN (E'archived', E'deleted', E'live')), CONSTRAINT \"sk_ck_3c664188fbdcc90c087836c8d57573a3\" CHECK (octet_length(\"panel\") BETWEEN 1 AND 96), CONSTRAINT \"sk_ck_260c14d585d43c709df3b4cb741265d0\" CHECK (\"privacy_generation\" >= 1), CONSTRAINT \"sk_ck_f4483157728281428780f082accbce36\" CHECK (\"revision\" >= 1), CONSTRAINT \"sk_ck_36336f966eba60838639caa68bba8a39\" CHECK (\"source_generation\" >= 1))",
      "CREATE UNIQUE INDEX \"sk_idx_ea5850ec2fc23e2989ba97c23e559402\" ON \"community\".\"soc_surface_instances\" (\"installation\", \"panel\", \"kind\", \"host_type\", \"host_key\")",
      "CREATE TABLE \"community\".\"soc_receipts\" (\"actor_kind\" varchar(16) COLLATE \"C\" NOT NULL, \"actor_ref\" varchar(609) COLLATE \"C\" NOT NULL, \"command_key\" varchar(128) COLLATE \"C\" NOT NULL, \"digest\" varchar(71) COLLATE \"C\" NOT NULL, \"guard_context\" text NOT NULL, \"id\" uuid NOT NULL, \"namespace\" varchar(384) COLLATE \"C\" NOT NULL, \"on_behalf_of\" varchar(609) COLLATE \"C\", \"outcome\" text, \"problem\" text, \"resource\" jsonb, \"revision\" bigint, CONSTRAINT \"sk_pk_a51b03f313c54aedcc20314cde1ee7e7\" PRIMARY KEY (\"id\"), CONSTRAINT \"sk_ck_b75dae470a08539fe4d8759792b04879\" CHECK (\"actor_kind\" IN (E'person', E'service', E'system')), CONSTRAINT \"sk_ck_da349d58ca2e8946517838576509525d\" CHECK (octet_length(\"actor_ref\") BETWEEN 1 AND 609), CONSTRAINT \"sk_ck_ac5fed51fe3418e54bee626064241c33\" CHECK (\"command_key\"::text ~ E'^[A-Za-z0-9][A-Za-z0-9._:-]{15,127}$'), CONSTRAINT \"sk_ck_870bef00d5a7e2dd77de7a20f767d416\" CHECK (\"digest\"::text ~ E'^sha256:[0-9a-f]{64}$'), CONSTRAINT \"sk_ck_6aa4b150a3b77ed0e11ad467e553de01\" CHECK (\"id\"::text ~ E'^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'), CONSTRAINT \"sk_ck_07806f8fa205c5515aa8db829f8db39e\" CHECK (octet_length(\"namespace\") BETWEEN 1 AND 384), CONSTRAINT \"sk_ck_8092e04bdc7ca8132a3445aa3209df5c\" CHECK (octet_length(\"on_behalf_of\") BETWEEN 1 AND 609), CONSTRAINT \"sk_ck_4807443f3cdc647bfa04034fce4fb7df\" CHECK (\"outcome\" IN (E'confirmed', E'rejected')), CONSTRAINT \"sk_ck_7690c76307a1d4ef047309a2f00877f8\" CHECK ((\"problem\" IS NOT NULL) = (\"outcome\" IS NOT DISTINCT FROM E'rejected')), CONSTRAINT \"sk_ck_fc4e192f02d521c7beb355650b1e7e29\" CHECK ((\"resource\" IS NOT NULL) = (\"outcome\" IS NOT DISTINCT FROM E'confirmed')), CONSTRAINT \"sk_ck_60b7edec047320e194f7ab34ac3b6a4a\" CHECK (jsonb_typeof(\"resource\") = 'object'), CONSTRAINT \"sk_ck_959450bcd3979e771c711b8594d062ba\" CHECK ((\"revision\" IS NOT NULL) = (\"outcome\" IS NOT DISTINCT FROM E'confirmed')), CONSTRAINT \"sk_ck_72cf2b61ca9a6e4f8492fb0bec02b76b\" CHECK (\"revision\" >= 1))",
      "CREATE UNIQUE INDEX \"sk_idx_879af4a2b15bf4486973b6c12520b1e1\" ON \"community\".\"soc_receipts\" (\"namespace\", \"command_key\")",
      "CREATE TABLE \"community\".\"soc_outbox\" (\"deliveries\" jsonb NOT NULL, \"digest\" varchar(71) COLLATE \"C\" NOT NULL, \"envelope\" text NOT NULL, \"event_id\" uuid NOT NULL, \"host_key\" varchar(512) COLLATE \"C\" NOT NULL, \"host_type\" varchar(96) COLLATE \"C\" NOT NULL, \"id\" uuid NOT NULL, \"incarnation\" bigint NOT NULL, \"installation\" varchar(64) COLLATE \"C\" NOT NULL, \"kind\" varchar(96) COLLATE \"C\" NOT NULL, \"panel\" varchar(96) COLLATE \"C\" NOT NULL, \"source_generation\" varchar(64) COLLATE \"C\" NOT NULL, CONSTRAINT \"sk_pk_e57db48963df81df9bd6f2e45fc1471d\" PRIMARY KEY (\"id\"), CONSTRAINT \"sk_ck_3a2f14c40501e45c3861775b14b70925\" CHECK (jsonb_typeof(\"deliveries\") = 'object'), CONSTRAINT \"sk_ck_7e16e2fea6943fdb0c1f28c68adfb42b\" CHECK (\"digest\"::text ~ E'^sha256:[0-9a-f]{64}$'), CONSTRAINT \"sk_ck_841d19410b025fd8f78d8eb3dbfa2f2b\" CHECK (\"event_id\"::text ~ E'^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'), CONSTRAINT \"sk_ck_d815dbed3abda0b2067c41797f3cc14b\" CHECK (octet_length(\"host_key\") BETWEEN 1 AND 512), CONSTRAINT \"sk_ck_edb6a233a02a2ffac4caf0fb83d67276\" CHECK (octet_length(\"host_type\") BETWEEN 1 AND 96), CONSTRAINT \"sk_ck_d51cefdc9f38e8bdc89ae8f5a67895bc\" CHECK (\"id\"::text ~ E'^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'), CONSTRAINT \"sk_ck_881c525d124f91a3d89fe922a67ccc79\" CHECK (\"incarnation\" >= 1), CONSTRAINT \"sk_ck_c9f3740314021cfa71bafba2cdc12769\" CHECK (octet_length(\"installation\") BETWEEN 1 AND 64), CONSTRAINT \"sk_ck_93fa2b2cbb9a99d050531f380cf6080e\" CHECK (octet_length(\"kind\") BETWEEN 1 AND 96), CONSTRAINT \"sk_ck_5cf6e32c1bf67142608919e4d162c24b\" CHECK (octet_length(\"panel\") BETWEEN 1 AND 96), CONSTRAINT \"sk_ck_88441822e022232588ff57e851834ca2\" CHECK (octet_length(\"source_generation\") BETWEEN 1 AND 64))",
      "CREATE UNIQUE INDEX \"sk_idx_5ab549f9d43f3aeff16c234e68694874\" ON \"community\".\"soc_outbox\" (\"installation\", \"panel\", \"source_generation\", \"event_id\")",
      "CREATE INDEX \"sk_idx_586f0bac63d1be583f771cc47e40e11d\" ON \"community\".\"soc_outbox\" (\"installation\", \"panel\", \"kind\", \"host_type\", \"host_key\", \"incarnation\", \"event_id\")",
      "CREATE TABLE \"community\".\"soc_tombstones\" (\"deleted_at\" timestamp(6) with time zone NOT NULL, \"host_key\" varchar(512) COLLATE \"C\" NOT NULL, \"host_type\" varchar(96) COLLATE \"C\" NOT NULL, \"incarnation\" bigint NOT NULL, \"installation\" varchar(64) COLLATE \"C\" NOT NULL, \"kind\" varchar(96) COLLATE \"C\" NOT NULL, \"max_revision\" bigint NOT NULL, \"panel\" varchar(96) COLLATE \"C\" NOT NULL, \"source_generation\" bigint NOT NULL, \"surface_id\" uuid NOT NULL, CONSTRAINT \"sk_pk_e3363a729142779dfa28b0b722a52b93\" PRIMARY KEY (\"installation\", \"panel\", \"kind\", \"host_type\", \"host_key\", \"incarnation\"), CONSTRAINT \"sk_ck_26537f3bdadc32874cb7cba0c0ea7a59\" CHECK (octet_length(\"host_key\") BETWEEN 1 AND 512), CONSTRAINT \"sk_ck_c407afee880e157f69373df835ad2947\" CHECK (octet_length(\"host_type\") BETWEEN 1 AND 96), CONSTRAINT \"sk_ck_33901572041262ca03f53276a5c33484\" CHECK (\"incarnation\" >= 1), CONSTRAINT \"sk_ck_761f2c3fb256da1343dc2399ead92f82\" CHECK (octet_length(\"installation\") BETWEEN 1 AND 64), CONSTRAINT \"sk_ck_1d002d994eeaaa45870d56bdaa1e43bd\" CHECK (octet_length(\"kind\") BETWEEN 1 AND 96), CONSTRAINT \"sk_ck_0f07bc6c851f784f865a0e9c70fc861b\" CHECK (\"max_revision\" >= 1), CONSTRAINT \"sk_ck_535b5fe6604a9dea992a8f7735bf0808\" CHECK (octet_length(\"panel\") BETWEEN 1 AND 96), CONSTRAINT \"sk_ck_1428bddd9927e427189c7e3133efbb6f\" CHECK (\"source_generation\" >= 1), CONSTRAINT \"sk_ck_658cee6e715b923ea34578b7e5b7ccc0\" CHECK (\"surface_id\"::text ~ E'^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'))",
      "CREATE TABLE \"community\".\"soc_groups\" (\"created_at\" timestamp(6) with time zone NOT NULL, \"host_key\" text COLLATE \"C\" NOT NULL, \"host_type\" varchar(96) COLLATE \"C\" NOT NULL, \"id\" uuid NOT NULL, \"installation\" varchar(64) COLLATE \"C\" NOT NULL, \"join_policy\" varchar(16) COLLATE \"C\" NOT NULL, \"membership_generation\" bigint NOT NULL, \"name\" text NOT NULL, \"panel\" varchar(96) COLLATE \"C\" NOT NULL, \"revision\" bigint NOT NULL, \"surface_digest\" varchar(64) COLLATE \"C\" NOT NULL, \"surface_incarnation\" bigint NOT NULL, \"surface_kind\" varchar(96) COLLATE \"C\" NOT NULL, \"updated_at\" timestamp(6) with time zone NOT NULL, \"visibility\" varchar(16) COLLATE \"C\" DEFAULT E'public' NOT NULL, CONSTRAINT \"sk_pk_e13d5396aa1bbf74180be154d263d202\" PRIMARY KEY (\"id\"), CONSTRAINT \"sk_ck_f496edc74c1f58061cd22e37cd9d812d\" CHECK (octet_length(\"host_key\") BETWEEN 1 AND 512), CONSTRAINT \"sk_ck_7a9bbde2ff356d99d8d508f1c2a56b0d\" CHECK (octet_length(\"host_type\") BETWEEN 1 AND 96), CONSTRAINT \"sk_ck_50faff7c1d43c9a8bcb0d08d076fda41\" CHECK (octet_length(\"installation\") BETWEEN 1 AND 64), CONSTRAINT \"sk_ck_601304d0cfff2b3491776ee38950a364\" CHECK (\"join_policy\" IN (E'approval', E'auto', E'closed', E'invite')), CONSTRAINT \"sk_ck_e504c0de278398caea5e30a94a531967\" CHECK (\"membership_generation\" >= 1), CONSTRAINT \"sk_ck_19239ba3f7730c5311b459838e869d92\" CHECK (octet_length(\"name\") BETWEEN 1 AND 512), CONSTRAINT \"sk_ck_8877065b9e738234c6fcfa288e67d8ae\" CHECK (octet_length(\"panel\") BETWEEN 1 AND 96), CONSTRAINT \"sk_ck_6cad017ad1d35a8981c126b13b84ab24\" CHECK (\"revision\" >= 1), CONSTRAINT \"sk_ck_bfb95ecdf96d70b1b1d707e34f5c9720\" CHECK (\"surface_digest\"::text ~ E'^[0-9a-f]{64}$'), CONSTRAINT \"sk_ck_fb0085b4f3ad20b0615f50ee7c8b939b\" CHECK (\"surface_incarnation\" >= 1), CONSTRAINT \"sk_ck_f2278f1a4267248bc22d27be65b6b4b2\" CHECK (octet_length(\"surface_kind\") BETWEEN 1 AND 96), CONSTRAINT \"sk_ck_4a3ed491b4c77dc24c58ef7111d248cf\" CHECK (\"id\"::text ~ E'^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'), CONSTRAINT \"sk_ck_58d2209a10a8d0d53f78b65c432ff4e2\" CHECK (\"visibility\" IN (E'private', E'public', E'secret')))",
      "CREATE UNIQUE INDEX \"sk_idx_375e81769e37edf40d51ced621273560\" ON \"community\".\"soc_groups\" (\"surface_digest\")",
      "CREATE TABLE \"community\".\"soc_group_members\" (\"actor_digest\" varchar(64) COLLATE \"C\" NOT NULL, \"actor_ref\" text COLLATE \"C\" NOT NULL, \"consent_generation\" bigint, \"consent_token\" text COLLATE \"C\", \"created_at\" timestamp(6) with time zone NOT NULL, \"group_id\" uuid NOT NULL, \"id\" uuid NOT NULL, \"revision\" bigint NOT NULL, \"role\" varchar(16) COLLATE \"C\" DEFAULT E'member' NOT NULL, \"state\" varchar(16) COLLATE \"C\" NOT NULL, \"updated_at\" timestamp(6) with time zone NOT NULL, CONSTRAINT \"sk_pk_5e70db5314bf35a476583163f4f36c77\" PRIMARY KEY (\"id\"), CONSTRAINT \"sk_ck_bdee85154778e82d69009ec080510ae6\" CHECK (\"actor_digest\"::text ~ E'^[0-9a-f]{64}$'), CONSTRAINT \"sk_ck_0faf9f65cc75a58079c72ab21542570c\" CHECK (octet_length(\"actor_ref\") BETWEEN 1 AND 609), CONSTRAINT \"sk_ck_d2aa889d29c1849304610dfa7e29d758\" CHECK (\"consent_generation\" >= 1), CONSTRAINT \"sk_ck_78ec479d6d97013ba26b1fe3b9246d5f\" CHECK (octet_length(\"consent_token\") BETWEEN 1 AND 512), CONSTRAINT \"sk_ck_6352f39bb5ef24cf283b6c128216e975\" CHECK (\"revision\" >= 1), CONSTRAINT \"sk_ck_b0b6e977ceac822b8107ae3d7db6f0f0\" CHECK (\"role\" IN (E'member', E'moderator', E'owner')), CONSTRAINT \"sk_ck_b8b2fa14d68f71e78db736a9e9461680\" CHECK (\"state\" IN (E'active', E'invited', E'left', E'pending')), CONSTRAINT \"sk_ck_40a9f197a1a71368c682af61be358cee\" CHECK (\"id\"::text ~ E'^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'))",
      "CREATE UNIQUE INDEX \"sk_idx_59db101e1aac5c50abe7c78ea5c70bec\" ON \"community\".\"soc_group_members\" (\"group_id\", \"actor_digest\")",
      "CREATE TABLE \"community\".\"soc_posts\" (\"audience\" jsonb NOT NULL, \"author_ref\" text COLLATE \"C\" NOT NULL, \"body\" text, \"body_format\" varchar(48) COLLATE \"C\" DEFAULT E'plain' NOT NULL, \"consent_generation\" bigint NOT NULL, \"content_state\" varchar(16) COLLATE \"C\" NOT NULL, \"created_at\" timestamp(6) with time zone NOT NULL, \"erased_at\" timestamp(6) with time zone, \"host_key\" text COLLATE \"C\" NOT NULL, \"host_type\" varchar(96) COLLATE \"C\" NOT NULL, \"id\" uuid NOT NULL, \"installation\" varchar(64) COLLATE \"C\" NOT NULL, \"media_refs\" jsonb NOT NULL, \"panel\" varchar(96) COLLATE \"C\" NOT NULL, \"privacy_revision\" bigint NOT NULL, \"publication_state\" varchar(16) COLLATE \"C\" NOT NULL, \"published_at\" timestamp(6) with time zone, \"revision\" bigint NOT NULL, \"safety_generation\" bigint NOT NULL, \"surface_digest\" varchar(64) COLLATE \"C\" NOT NULL, \"surface_incarnation\" bigint NOT NULL, \"surface_kind\" varchar(96) COLLATE \"C\" NOT NULL, \"updated_at\" timestamp(6) with time zone NOT NULL, \"visibility\" varchar(16) COLLATE \"C\" NOT NULL, CONSTRAINT \"sk_pk_a3852624870943ebd096126d5f1405b0\" PRIMARY KEY (\"id\"), CONSTRAINT \"sk_ck_41e1fc9e80b7108b328d56eafd386377\" CHECK (jsonb_typeof(\"audience\") = 'object'), CONSTRAINT \"sk_ck_e13b77515daa25c7ebeb8e1eee2e8b64\" CHECK (octet_length(\"author_ref\") BETWEEN 1 AND 609), CONSTRAINT \"sk_ck_89b14581c7a9eabf43e77bdadc2201c1\" CHECK ((\"body\" IS NOT NULL) = (\"content_state\" IS NOT DISTINCT FROM E'retained')), CONSTRAINT \"sk_ck_fd3e64ff0a00ad4c27b65d285793936f\" CHECK (\"consent_generation\" >= 1), CONSTRAINT \"sk_ck_d7eaa1254604c046df3d6e79995bbc16\" CHECK (\"content_state\" IN (E'erased', E'retained')), CONSTRAINT \"sk_ck_782705a1933890bc3b350b966cac8835\" CHECK ((\"erased_at\" IS NOT NULL) = (\"content_state\" IS NOT DISTINCT FROM E'erased')), CONSTRAINT \"sk_ck_a172348d6b24c3d489303adf4a3ef145\" CHECK (octet_length(\"host_key\") BETWEEN 1 AND 512), CONSTRAINT \"sk_ck_84230974a0fbe82fd1b3badcdaefe436\" CHECK (octet_length(\"host_type\") BETWEEN 1 AND 96), CONSTRAINT \"sk_ck_6d45d6c1c7b74ba9f57e984655217519\" CHECK (octet_length(\"installation\") BETWEEN 1 AND 64), CONSTRAINT \"sk_ck_dc14a78df13c00c8fd56b587b6009241\" CHECK (octet_length(\"panel\") BETWEEN 1 AND 96), CONSTRAINT \"sk_ck_91b9c23028f7920ce4d28409bdae10cf\" CHECK (\"privacy_revision\" >= 1), CONSTRAINT \"sk_ck_48e40730adf0069e2d3c3158f5d72b0d\" CHECK (\"publication_state\" IN (E'held', E'pending', E'published', E'rejected')), CONSTRAINT \"sk_ck_c8e2f2cb5176791d1dc0f35c75c90bc1\" CHECK (\"revision\" >= 1), CONSTRAINT \"sk_ck_0624271b6366a7b746be35a61a4c49d7\" CHECK (\"safety_generation\" >= 1), CONSTRAINT \"sk_ck_428beb03c4584d0e312452c8b8eb6d95\" CHECK (\"surface_digest\"::text ~ E'^[0-9a-f]{64}$'), CONSTRAINT \"sk_ck_f17c13648f1dea9d3159334a702ec89c\" CHECK (\"surface_incarnation\" >= 1), CONSTRAINT \"sk_ck_3771939738506f38fc35000c8d655c18\" CHECK (octet_length(\"surface_kind\") BETWEEN 1 AND 96), CONSTRAINT \"sk_ck_d15195fc6f01764e75582aeb0532c064\" CHECK (\"id\"::text ~ E'^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'), CONSTRAINT \"sk_ck_33eab349d01df61986684dfb32a35dee\" CHECK (\"visibility\" IN (E'deleted', E'hidden', E'visible')))",
      "CREATE INDEX \"sk_idx_71fa8af1e9b7a30904e8358b67ba1a39\" ON \"community\".\"soc_posts\" (\"surface_digest\", \"published_at\", \"id\")",
      "CREATE TABLE \"community\".\"soc_post_revisions\" (\"action\" varchar(32) COLLATE \"C\" NOT NULL, \"actor_ref\" text COLLATE \"C\" NOT NULL, \"audience\" jsonb NOT NULL, \"body\" text, \"body_format\" varchar(48) COLLATE \"C\" DEFAULT E'plain' NOT NULL, \"created_at\" timestamp(6) with time zone NOT NULL, \"id\" uuid NOT NULL, \"media_refs\" jsonb NOT NULL, \"post_id\" uuid NOT NULL, \"privacy_revision\" bigint NOT NULL, \"publication_state\" varchar(16) COLLATE \"C\" NOT NULL, \"reason\" text, \"revision\" bigint NOT NULL, \"visibility\" varchar(16) COLLATE \"C\" NOT NULL, CONSTRAINT \"sk_pk_6a1ddc4b82e48c2bcc3d8c9a4ccc15a5\" PRIMARY KEY (\"id\"), CONSTRAINT \"sk_ck_efd6d26bf99eed4a2bd67d01ea458963\" CHECK (\"action\" IN (E'audience', E'create', E'delete', E'edit', E'erase', E'hide', E'hold', E'publish', E'reject', E'restore')), CONSTRAINT \"sk_ck_b0b778f3eef041aa8bebc77f0f07cca3\" CHECK (octet_length(\"actor_ref\") BETWEEN 1 AND 609), CONSTRAINT \"sk_ck_ad3c91baefeb09fec452395ae0a1eca7\" CHECK (jsonb_typeof(\"audience\") = 'object'), CONSTRAINT \"sk_ck_1967be737689732c9f3c5165756fa17c\" CHECK (\"privacy_revision\" >= 1), CONSTRAINT \"sk_ck_a77fd430681773a3de7a933b0c35b4bc\" CHECK (\"publication_state\" IN (E'held', E'pending', E'published', E'rejected')), CONSTRAINT \"sk_ck_a56c6baee6aeaf884fc786e1e1ec2757\" CHECK (\"revision\" >= 1), CONSTRAINT \"sk_ck_3ac2616bb7b5d576e2774b9c8fa5c7bf\" CHECK (\"id\"::text ~ E'^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'), CONSTRAINT \"sk_ck_cea726ac906f132c27c8b8c83728b570\" CHECK (\"visibility\" IN (E'deleted', E'hidden', E'visible')))",
      "CREATE UNIQUE INDEX \"sk_idx_64bc06190ccc34d81233c460e5898b58\" ON \"community\".\"soc_post_revisions\" (\"post_id\", \"revision\")",
      "ALTER TABLE \"community\".\"soc_group_members\" ADD CONSTRAINT \"sk_fk_ba168442a24b2eef6ab39221bea07ddf\" FOREIGN KEY (\"group_id\") REFERENCES \"community\".\"soc_groups\" (\"id\") ON DELETE RESTRICT",
      "ALTER TABLE \"community\".\"soc_post_revisions\" ADD CONSTRAINT \"sk_fk_17390802f3f26e8119b4cc28ecef1d62\" FOREIGN KEY (\"post_id\") REFERENCES \"community\".\"soc_posts\" (\"id\") ON DELETE RESTRICT"
    ]
  }
}
JSON;

    private const string DIGEST = '3fa2f781d697d4d90cdd169254952993f557d8a2c7bd13240b42486cc3a33d03';

    public function up(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        $this->apply(up: true);
    }

    public function down(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        $connection = DB::connection();
        $runId = getenv('TEST_RUN_ID');
        if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || ! is_string($runId)
            || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $runId) !== 1) {
            throw new RuntimeException('SocKit rollback requires a disposable test run.');
        }
        $database = $connection->selectOne("SELECT datname, shobj_description(oid, 'pg_database') AS marker FROM pg_database WHERE datname = current_database()");
        if ($database?->datname !== 'edufy_clean_'.$runId || $database->marker !== 'edufy-test-run:'.$runId) {
            throw new RuntimeException('SocKit rollback requires the database owned by this test run.');
        }
        $this->apply(up: false);
    }

    private function apply(bool $up): void
    {
        $json = self::SNAPSHOT;
        if (! hash_equals(self::DIGEST, hash('sha256', $json))) {
            throw new RuntimeException('SNAPSHOT_INTEGRITY_INVALID');
        }
        $snapshot = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        if ($snapshot['format_version'] !== 1 || $snapshot['mode'] !== 'initial_snapshot') {
            throw new RuntimeException('SNAPSHOT_FORMAT_UNSUPPORTED');
        }
        // The migrator already holds the owner's only PostgreSQL session.
        $connection = DB::connection();
        $config = $connection->getConfig();
        if ($connection->getDriverName() !== 'pgsql' || ($config['driver'] ?? null) !== 'pgsql') {
            throw new RuntimeException('SNAPSHOT_DRIVER_UNSUPPORTED');
        }
        // Laravel strips read/write keys when it builds a split connection. Inspect the
        // unresolved read PDO too; do not let a sanitized config hide ambiguous routing.
        if ($connection->getRawReadPdo() !== null) {
            throw new RuntimeException('SNAPSHOT_ENDPOINT_AMBIGUOUS');
        }
        foreach (['url', 'dsn', 'read', 'write'] as $key) {
            if (isset($config[$key]) && $config[$key] !== '' && $config[$key] !== []) {
                throw new RuntimeException('SNAPSHOT_ENDPOINT_AMBIGUOUS');
            }
        }
        // A run-owned clean install has its own database name. Bind to the Community owner's
        // configured database and deployment while retaining the generated catalog and DDL guards.
        $location = ['schema' => 'community', 'database' => config('database.connections.pgsql.database')];
        $deployment = config('sockit.storage.deployments.community');
        $primary = $deployment['endpoint'];
        $endpoints = [];
        foreach ([$primary, ...$deployment['aliases']] as $endpoint) {
            $endpoints[] = $this->endpoint($endpoint['host'], $endpoint['port']);
        }
        if (($config['database'] ?? null) !== $location['database'] || ($config['search_path'] ?? null) !== 'community'
            || ! in_array($this->endpoint($config['host'] ?? null, $config['port'] ?? 5432), $endpoints, true)) {
            throw new RuntimeException('SNAPSHOT_CONNECTION_CHANGED');
        }
        // Uses the write PDO exclusively. Credentials may rotate; they are absent from the snapshot.
        try {
            $pdo = $connection->getPdo();
        } catch (Throwable) {
            throw new RuntimeException('SNAPSHOT_CONNECTION_UNAVAILABLE');
        }
        $ownsTransaction = ! $pdo->inTransaction();
        $savepoint = 'sockit_snapshot_'.substr(self::DIGEST, 0, 16);
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec('SAVEPOINT '.$savepoint);
        }
        try {
            $row = $pdo->query('SELECT current_database() AS db, host(inet_server_addr()) AS address, inet_server_port() AS port')->fetch(PDO::FETCH_ASSOC);
            if ($row['db'] !== $location['database']) {
                throw new RuntimeException('SNAPSHOT_CONNECTION_CHANGED');
            }
            if ($row['address'] !== null) {
                if (! in_array($this->endpoint($row['address'], $row['port']), $endpoints, true)) {
                    throw new RuntimeException('SNAPSHOT_CONNECTION_CHANGED');
                }
            } else {
                $socket = $pdo->query("SELECT current_setting('port') AS port, current_setting('unix_socket_directories') AS directories")->fetch(PDO::FETCH_ASSOC);
                $sockets = array_map(fn (string $host): string => $this->endpoint(trim($host), $socket['port']), explode(',', $socket['directories']));
                if (! in_array($this->endpoint($config['host'] ?? null, $config['port'] ?? 5432), $sockets, true)) {
                    throw new RuntimeException('SNAPSHOT_CONNECTION_CHANGED');
                }
            }
            // Shared namespace lock serializes cooperating snapshots, including alias connections.
            $lock = $pdo->prepare('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))');
            $lock->execute(['sockit.snapshot:'.$location['database'].':'.$location['schema']]);
            $schema = $pdo->prepare('SELECT oid FROM pg_namespace WHERE nspname = ?');
            $schema->execute([$location['schema']]);
            if ($schema->fetchColumn() === false) {
                throw new RuntimeException('SNAPSHOT_SCHEMA_MISSING');
            }
            $previousPath = $pdo->query('SHOW search_path')->fetchColumn();
            // Stable pg_get_* output for catalog fingerprints regardless of caller search_path.
            $pdo->exec('SET LOCAL search_path TO pg_catalog');
            if ($up) {
                $catalog = $pdo->prepare('SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname = ? AND c.relname = ?');
                foreach ($snapshot['relations'] as $relation) {
                    $catalog->execute([$location['schema'], $relation]);
                    if ($catalog->fetchColumn() !== false) {
                        throw new RuntimeException('SNAPSHOT_UNMANAGED_OBJECT');
                    }
                }
                foreach ($snapshot['program']['up'] as $sql) {
                    $pdo->exec($sql);
                }
                foreach ($snapshot['program']['tables'] as $table) {
                    $state = $this->catalog(pdo: $pdo, table: $table);
                    $receipt = 'sockit.snapshot.v1:'.self::DIGEST.':'.$state['oid'].':'.$state['signature'];
                    $pdo->exec('COMMENT ON TABLE '.$table.' IS '.$pdo->quote($receipt));
                }
            } else {
                // Lock the entire owned set before checking any receipt or removing any object.
                foreach ($snapshot['program']['tables'] as $table) {
                    $pdo->exec('LOCK TABLE '.$table.' IN ACCESS EXCLUSIVE MODE');
                }
                foreach ($snapshot['program']['tables'] as $table) {
                    $state = $this->catalog(pdo: $pdo, table: $table);
                    $expected = 'sockit.snapshot.v1:'.self::DIGEST.':'.$state['oid'].':'.$state['signature'];
                    if (! is_string($state['receipt']) || ! hash_equals($expected, $state['receipt'])) {
                        throw new RuntimeException('SNAPSHOT_OWNERSHIP_CHANGED');
                    }
                }
                foreach ($snapshot['program']['down'] as $sql) {
                    $pdo->exec($sql);
                }
            }
            $restore = $pdo->prepare("SELECT set_config('search_path', ?, true)");
            $restore->execute([$previousPath]);
            if ($ownsTransaction) {
                $pdo->commit();
            } else {
                $pdo->exec('RELEASE SAVEPOINT '.$savepoint);
            }
        } catch (Throwable $error) {
            if ($ownsTransaction) {
                $pdo->rollBack();
            } else {
                $pdo->exec('ROLLBACK TO SAVEPOINT '.$savepoint);
                $pdo->exec('RELEASE SAVEPOINT '.$savepoint);
            }
            if ($error instanceof PDOException) {
                // No connection credentials, DSN, user data or driver diagnostics escape.
                throw new RuntimeException('SNAPSHOT_DDL_FAILED');
            }
            throw $error;
        }
    }

    /** Structural signature includes OIDs: a same-name replacement cannot inherit ownership.
     * Row contents and volatile statistics are deliberately absent. New columns/indexes/triggers,
     * policies/rules/constraints or altered defaults make this initial rollback refuse.
     * Incoming FKs/views are protected by PostgreSQL DROP RESTRICT, within this same transaction.
     *
     * @return array{oid:mixed, signature:mixed, receipt:mixed}
     */
    private function catalog(PDO $pdo, string $table): array
    {
        $query = $pdo->prepare(<<<'SQL'
SELECT c.oid::text AS oid, obj_description(c.oid, 'pg_class') AS receipt,
md5(jsonb_build_object(
    'relation', jsonb_build_array(c.relkind, c.relpersistence, c.relowner, c.relam, c.reltablespace, c.relispartition, c.relrowsecurity, c.relforcerowsecurity, c.reloptions),
    'columns', (SELECT jsonb_agg(jsonb_build_array(a.attnum, a.attname, a.atttypid, a.atttypmod, a.attcollation, a.attnotnull, a.attidentity, a.attgenerated, a.attisdropped, pg_get_expr(d.adbin, d.adrelid)) ORDER BY a.attnum) FROM pg_attribute a LEFT JOIN pg_attrdef d ON d.adrelid=a.attrelid AND d.adnum=a.attnum WHERE a.attrelid=c.oid AND a.attnum>0),
    'constraints', (SELECT jsonb_agg(jsonb_build_array(k.oid, k.conname, k.contype, k.convalidated, k.condeferrable, k.condeferred, pg_get_constraintdef(k.oid)) ORDER BY k.conname) FROM pg_constraint k WHERE k.conrelid=c.oid),
    'indexes', (SELECT jsonb_agg(jsonb_build_array(i.indexrelid, i.indisvalid, i.indisready, pg_get_indexdef(i.indexrelid)) ORDER BY i.indexrelid) FROM pg_index i WHERE i.indrelid=c.oid),
    'triggers', (SELECT jsonb_agg(jsonb_build_array(t.oid, t.tgname, pg_get_triggerdef(t.oid), t.tgenabled) ORDER BY t.oid) FROM pg_trigger t WHERE t.tgrelid=c.oid AND NOT t.tgisinternal),
    'policies', (SELECT jsonb_agg(to_jsonb(p) ORDER BY p.oid) FROM pg_policy p WHERE p.polrelid=c.oid),
    'automatic_dependents', (SELECT jsonb_agg(jsonb_build_array(d.classid, d.objid, d.objsubid, d.refobjsubid, d.deptype) ORDER BY d.classid, d.objid, d.objsubid, d.refobjsubid, d.deptype) FROM pg_depend d WHERE d.refclassid='pg_class'::regclass AND d.refobjid=c.oid AND d.deptype IN ('a','i')),
    'rules', (SELECT jsonb_agg(jsonb_build_array(r.oid, pg_get_ruledef(r.oid)) ORDER BY r.oid) FROM pg_rewrite r WHERE r.ev_class=c.oid)
)::text) AS signature
FROM pg_class c WHERE c.oid = to_regclass(?) AND c.relkind = 'r'
SQL);
        $query->execute([$table]);
        $state = $query->fetch(PDO::FETCH_ASSOC);
        if (! is_array($state)) {
            throw new RuntimeException('SNAPSHOT_OWNERSHIP_CHANGED');
        }

        return $state;
    }

    private function endpoint(mixed $host, mixed $port): string
    {
        if (! is_string($host) || $host === '' || ! (is_int($port) || (is_string($port) && ctype_digit($port))) || (int) $port < 1 || (int) $port > 65535) {
            throw new RuntimeException('SNAPSHOT_ENDPOINT_AMBIGUOUS');
        }
        if (str_starts_with($host, '/')) {
            if (preg_match('~^/[a-zA-Z0-9_./-]+$~D', $host) !== 1) {
                throw new RuntimeException('SNAPSHOT_ENDPOINT_AMBIGUOUS');
            }
            $parts = array_values(array_filter(explode('/', $host), fn (string $part): bool => $part !== '' && $part !== '.'));
            if ($parts === [] || in_array('..', $parts, true)) {
                throw new RuntimeException('SNAPSHOT_ENDPOINT_AMBIGUOUS');
            }

            return 'unix:/'.implode('/', $parts).':'.(int) $port;
        }
        $host = strtolower(rtrim($host, '.'));
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $host = '['.inet_ntop(inet_pton($host)).']';
        } elseif (strlen($host) > 253 || preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $host) !== 1) {
            throw new RuntimeException('SNAPSHOT_ENDPOINT_AMBIGUOUS');
        }

        return 'tcp:'.$host.':'.(int) $port;
    }
};
