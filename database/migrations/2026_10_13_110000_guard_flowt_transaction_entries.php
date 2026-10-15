<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Defensa en profundidad del libro: aunque algún código se salte la capa de aplicación,
        // un asiento no puede cruzar cuentas ni divisas, ni cambiar una vez escrito.
        DB::unprepared(<<<'SQL'
            -- OR REPLACE: al recrear el esquema (migrate:fresh) las tablas se eliminan, pero las funciones no.
            CREATE OR REPLACE FUNCTION flowt_guard_transaction_entry() RETURNS trigger AS $$
            DECLARE
                transaction_user uuid;
                transaction_currency char(3);
                wallet_user uuid;
                wallet_currency char(3);
            BEGIN
                IF TG_OP = 'UPDATE' THEN
                    RAISE EXCEPTION 'Los asientos de Flowt no se modifican' USING ERRCODE = 'check_violation';
                END IF;

                SELECT user_id, currency INTO transaction_user, transaction_currency
                    FROM flowt_transactions WHERE id = NEW.transaction_id;
                SELECT user_id, currency INTO wallet_user, wallet_currency
                    FROM flowt_wallets WHERE id = NEW.wallet_id;

                IF transaction_user IS DISTINCT FROM NEW.user_id OR wallet_user IS DISTINCT FROM NEW.user_id THEN
                    RAISE EXCEPTION 'El asiento, su movimiento y su cartera deben ser de la misma cuenta' USING ERRCODE = 'check_violation';
                END IF;
                IF transaction_currency IS DISTINCT FROM wallet_currency THEN
                    RAISE EXCEPTION 'El asiento y su cartera deben tener la divisa del movimiento' USING ERRCODE = 'check_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER flowt_transaction_entries_guard
                BEFORE INSERT OR UPDATE ON flowt_transaction_entries
                FOR EACH ROW EXECUTE FUNCTION flowt_guard_transaction_entry();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS flowt_transaction_entries_guard ON flowt_transaction_entries; DROP FUNCTION IF EXISTS flowt_guard_transaction_entry();');
    }
};
