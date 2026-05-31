<?php
class StatTracker {
    private $conn;

    public function __construct($db) {
        $this->conn = $db;
    }

    // 🏆 1. Actualizează Clasamentul (League Standings)
    public function updateStandings($instance_id, $home_id, $away_id, $home_goals, $away_goals) {
        $this->processTeamStanding($instance_id, $home_id, $home_goals, $away_goals);
        $this->processTeamStanding($instance_id, $away_id, $away_goals, $home_goals);
    }

    private function processTeamStanding($instance_id, $team_id, $gf, $ga) {
        $points = 0; $won = 0; $drawn = 0; $lost = 0;

        if ($gf > $ga) { $points = 3; $won = 1; }
        elseif ($gf == $ga) { $points = 1; $drawn = 1; }
        else { $lost = 1; }

        // Folosim INSERT ... ON DUPLICATE KEY UPDATE pentru a scrie curat
        $query = "INSERT INTO league_standings (instance_id, team_id, played, won, drawn, lost, goals_for, goals_against, points) 
                  VALUES (:iid, :tid, 1, :w, :d, :l, :gf, :ga, :pts)
                  ON DUPLICATE KEY UPDATE 
                  played = played + 1, won = won + :w, drawn = drawn + :d, lost = lost + :l,
                  goals_for = goals_for + :gf, goals_against = goals_against + :ga, points = points + :pts";

        $stmt = $this->conn->prepare($query);
        $stmt->execute([
            ':iid' => $instance_id, ':tid' => $team_id,
            ':w' => $won, ':d' => $drawn, ':l' => $lost,
            ':gf' => $gf, ':ga' => $ga, ':pts' => $points
        ]);
    }

    // 📈 2. Actualizează Statisticile Jucătorilor (Note, Goluri, Cartonașe)
    public function updatePlayerStats($season, $ratings, $events) {
        foreach ($ratings as $player_id => $rating) {
            $goals = isset($events[$player_id]['goals']) ? $events[$player_id]['goals'] : 0;
            $yellows = isset($events[$player_id]['yellows']) ? $events[$player_id]['yellows'] : 0;
            $reds = isset($events[$player_id]['reds']) ? $events[$player_id]['reds'] : 0;

            // Verificăm dacă jucătorul are deja stats în acest sezon
            $stmt = $this->conn->prepare("SELECT matches_played, average_rating FROM player_stats WHERE player_id = :pid AND season = :season");
            $stmt->execute([':pid' => $player_id, ':season' => $season]);
            $current_stats = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($current_stats) {
                // Formula de recalcular a mediei: ((media_veche * meciuri_vechi) + nota_noua) / (meciuri_vechi + 1)
                $old_matches = $current_stats['matches_played'];
                $old_avg = $current_stats['average_rating'];
                $new_avg = (($old_avg * $old_matches) + $rating) / ($old_matches + 1);

                $updateQ = "UPDATE player_stats 
                            SET matches_played = matches_played + 1, goals = goals + :g, 
                                yellow_cards = yellow_cards + :yc, red_cards = red_cards + :rc, 
                                average_rating = :avg
                            WHERE player_id = :pid AND season = :season";
                $this->conn->prepare($updateQ)->execute([
                    ':g' => $goals, ':yc' => $yellows, ':rc' => $reds,
                    ':avg' => round($new_avg, 2), ':pid' => $player_id, ':season' => $season
                ]);
            } else {
                // Primul meci al sezonului pentru acest jucător
                $insertQ = "INSERT INTO player_stats (player_id, season, matches_played, goals, yellow_cards, red_cards, average_rating) 
                            VALUES (:pid, :season, 1, :g, :yc, :rc, :avg)";
                $this->conn->prepare($insertQ)->execute([
                    ':pid' => $player_id, ':season' => $season,
                    ':g' => $goals, ':yc' => $yellows, ':rc' => $reds, ':avg' => $rating
                ]);
            }
        }
    }// 🚑 3. Consecințele Meciului (Condiție fizică și Suspendări)
    public function applyPostMatchConsequences($events) {
        /*
         * Presupunem că în tabela `player_core` ai o coloană `fitness` (sau `condition`) de la 0 la 100
         * și o coloană `is_suspended` (0 sau 1).
         */

        // Query pentru scăderea condiției fizice. Folosim stamina_max pentru a decide cât obosește!
        // Un jucător cu stamina 20 va pierde 15% fitness. Unul cu stamina 5 va pierde 30%.
        $updateFitness = $this->conn->prepare("
            UPDATE player_core pc 
            JOIN attributes_outfield ao ON pc.player_id = ao.player_id 
            SET pc.fitness = GREATEST(10, pc.fitness - (35 - ao.stamina_max)) 
            WHERE pc.player_id = :pid
        ");

        // Fallback pentru portari (portarii au tabela attributes_goalkeeper, obosesc mult mai puțin)
        $updateFitnessGK = $this->conn->prepare("
            UPDATE player_core 
            SET fitness = GREATEST(10, fitness - 5) 
            WHERE player_id = :pid AND is_GK = 1
        ");

        // Query pentru suspendare
        $suspendPlayer = $this->conn->prepare("
            UPDATE player_core 
            SET is_suspended = 1 
            WHERE player_id = :pid
        ");

        foreach ($events as $player_id => $data) {
            // Aflăm dacă jucătorul e portar sau jucător de câmp (printr-un select rapid, desi pt XAMPP e instant)
            $checkGK = $this->conn->prepare("SELECT is_GK FROM player_core WHERE player_id = :pid");
            $checkGK->execute([':pid' => $player_id]);
            $isGK = $checkGK->fetchColumn();

            // 1. Scădem condiția fizică
            if ($isGK == 1) {
                $updateFitnessGK->execute([':pid' => $player_id]);
            } else {
                $updateFitness->execute([':pid' => $player_id]);
            }

            // 2. Aplicăm suspendarea dacă a luat cartonaș roșu
            if ($data['reds'] > 0) {
                $suspendPlayer->execute([':pid' => $player_id]);
            }
        }
    }
}
?>