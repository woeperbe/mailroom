-- SOGo user source: a view over the mailroom.mailbox table.
-- SOGo creates its own tables (profiles, folders, sessions, ...) in this
-- database automatically on first start.
CREATE OR REPLACE
  SQL SECURITY DEFINER
  VIEW sogo_users AS
SELECT m.username AS c_uid,
       m.username AS c_name,
       m.password AS c_password,
       IF(m.name = '', m.username, m.name) AS c_cn,
       IF(m.send_as = '', m.username, m.send_as) AS mail,   -- default sender address in the webmail
       m.domain   AS domain
  FROM mailroom.mailbox m
  JOIN mailroom.domain d ON d.domain = m.domain
 WHERE m.active = 1 AND d.active = 1;
