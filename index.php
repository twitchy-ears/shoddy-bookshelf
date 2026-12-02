<?php 
session_start();

set_time_limit(300);
$debug = FALSE;

# The books directory is presumed to be a calibre library in the form
# of
# "books/Author Name/Book/"
#
# The output_dir defaults to html/ and is where copies of epub files
# are put after conversion with pandoc
$library_dir = "books";
$calibre_db = "$library_dir/metadata.db";
$pdo = NULL;
$output_dir = "html";
$pandoc_bin = "/usr/bin/pandoc";

$forbidden_bookdir_pattern = '/#/';

if (isset($_GET["debug"])) {
  $debug = TRUE;
  error_reporting(E_ALL);
  ini_set('display_errors', '1');
}

function ddmsg($message) {
  global $debug;
  if ($debug) {

    if (is_array($message)) {
      print date("H:i:s") . " array dump: <br /><pre>";
      print_r($message);
      print "</pre><br />\n";
    }
    else {
      print date("H:i:s") . ": $message<br />\n";
    }
  }
}

# We use session variables to hold things like the no-filter value,
# this enables someone to destroy the session for testing or whatever.
if (isset($_GET["logout"]))
{
  // Unset all session variables
  session_unset();
  
  // Destroy the session
  session_destroy();
  
  echo "All session variables dropped, you are logged out.<br />\n";
}



$url_args = array();

# Should include an ignore_filters array of /foo/ patterns which are
# tested against metadata but not tags.
$filter_file = "filter.php";
$ignore_filters = array();
$ignore_tags = array();
if (file_exists($filter_file)) {
  ddmsg("including '$filter_file'");
  include_once($filter_file);
}

# This block works out if we're ignoring the filters above.
$ignore_all_filters = false;
if (isset($ignore_no_filter_key) && strlen($ignore_no_filter_key) > 0) {
  if (isset($_GET["no-filter"])
      && strcmp($_GET["no-filter"], $ignore_no_filter_key) == 0)
  {
    echo "Ignoring filters because 'no-filter' set to the key<br />";
    $ignore_all_filters = true;
    $_SESSION["ignore_all_filters"] = "yes";
  }
}

if (isset($_SESSION["ignore_all_filters"])
    && strlen($_SESSION["ignore_all_filters"]) > 0)
{
  echo "Ignoring filters because 'no-filter' set from session<br />";
  $ignore_all_filters = true;
}

# This basically resets them, we also attempt to ignore them below but
# this should deal with it.
if ($ignore_all_filters == true) {
  $ignore_filters = array();
  $ignore_tags = array();
}


# Custom fields, put them in custom_fields.php in the format:
$custom_fields_file = "custom_fields.php";
$custom_fields = array();
if (file_exists($custom_fields_file)) {
  include_once($custom_fields_file);
}

function generate_self_link_url($url_args, $additional) {
  $all_args = array_merge($url_args, $additional);
  
  $first = array_shift($all_args);
  $rest = implode('&', $all_args);
  
  $url = $_SERVER["PHP_SELF"];
  if (isset($first) && strlen($first) > 0)
  {
    $url .= "?$first";
  }
  if (isset($rest) && strlen($rest) > 0)
  {
    $url .= "&$rest";
  }
  
  return $url;
}

# These are all our buttons and search options
function generate_search_form_buttons($current_search) {
  global $ignore_all_filters;
  
  if ($current_search == NULL || strlen($current_search) == 0) {
    $current_search = "";
  }

  $form_output = "";

  $form_output .= "<form style=\"display: inline;\" action=\"" . $_SERVER["PHP_SELF"] . "\" method=\"get\">
  Search metadata: <input type=\"text\" name=\"search\" value=\"$current_search\">
  <input type=\"submit\" value=\"Search\"></form><br /><br />\n";
  
  $form_output .= "<form style=\"display: inline;\" action=\"" . $_SERVER["PHP_SELF"] . "\" method=\"get\">
  <input type=\"hidden\" name=\"tag_dump\" value=\"tag_dump\">
  <input type=\"submit\" value=\"List all tags\"></form>";

  $form_output .= " | ";
  
  $form_output .=  "<form style=\"display: inline;\" action=\"" . $_SERVER["PHP_SELF"] . "\" method=\"get\">
  <input type=\"hidden\" name=\"author_dump\" value=\"author_dump\">
  <input type=\"submit\" value=\"List all authors\">";
  $form_output .= "</form>";

  $form_output .= " | ";
  
  $form_output .= "<form style=\"display:inline;\" action=\"" . $_SERVER["PHP_SELF"] . "\" method=\"get\">
  <input type=\"hidden\" name=\"search\" value=\"NO_REALLY_ALL_BOOKS\">
  <input type=\"submit\" value=\"List all books\"></form>";

  $form_output .= "<br />";

  return $form_output;
}

# pandoc -f epub -t html -o index.html file.epub --self-contained

# Takes a target metadata.opf file and a wanted extension (like
# 'epub') and attempts to find a version of the book in that format.
function get_bookfile_from_metadata($target, $extension) {
  # print "Checking $target<br />";
  if (file_exists($target)) {
    $dir = preg_replace("/\/metadata.opf$/", "", $target);
    if (is_dir($dir)) {
      $dh = opendir($dir);
      while ($item = readdir($dh)) {
        $path = $dir . '/' . $item;
        if (preg_match("/\." . $extension . "$/i", $item) && file_exists($path)) {
          return $path;
        }
      }
    }
  }
}

# Takes a target metadata.opf file and returns an existing epub file if one exists.
function get_epub_from_metadata($target) {
  return get_bookfile_from_metadata($target, 'epub');
}

# Takes a target metadata.opf file and looks for likely book cover files.
function get_cover_from_metadata($target) {
  if (file_exists($target)) {
    $dir = preg_replace("/\/metadata.opf$/", "", $target);
    if (is_dir($dir)) {
      $dh = opendir($dir);
      while ($item = readdir($dh)) {
        $path = $dir . '/' . $item;
        if (preg_match("/^cover.(png|jpg|jpeg)$/i", $item) && file_exists($path)) {
          return $path;
        }
      }
    }
  }
}

function bookdir_to_symlink_dir($target) {
  global $forbidden_bookdir_pattern;
  global $output_dir;
  
  if (preg_match($forbidden_bookdir_pattern, $target)) {
    $flat_str = preg_replace('/[^a-z0-9_]/i', '', $target);
    $link_path = '../' . $target;
    $new_path = $output_dir . '/' . $flat_str;

    return array($link_path, $new_path);
  }

  return NULL;
}

# Searches the books/ directory and returns an array of metadata.opf files
#
# If any directory contains # (or in future other naughty characters)
# it'll symlink that directory into HTML and return that.

function generate_metadata_file_list($target) {
  global $output_dir;
  global $forbidden_bookdir_pattern;
  
  $metadata_files = array();

  if (! is_dir($target)) {
    return $metadata_files;
  }
  
  $lib = opendir($target);
  while($item = readdir($lib)) {
    # print "$item<br />\n";
    $author_dirpath = $target . '/' . $item;

    # If we have a non . start directory open it
    if (! preg_match('/^\./', $item) && is_dir($author_dirpath)) {
      $author_dh = opendir($author_dirpath);

      # Assume that any directories not starting with . are books
      while ($bookdir = readdir($author_dh)) {
	      if (! preg_match('/^\./', $bookdir) && is_dir($author_dirpath)) {
	        $book_dirpath = $author_dirpath . '/' . $bookdir;
          
          # Fix for paths with # and similar crap in
          $symdata = bookdir_to_symlink_dir($book_dirpath);
          if (is_array($symdata)) {
            # print "Using symdata<br />";
            # print "<pre>";
            # print_r($symdata);
            # print "</pre>";
            
            if (isset($symdata[1]) && ! is_link($symdata[1])) {
              symlink($symdata[0], $symdata[1]);
            }
            $book_dirpath = $symdata[1];
          }

	        # Look up if we have a metadata file for each book
	        $meta_path = $book_dirpath . '/' . "metadata.opf";
	        if (file_exists($meta_path)) {
	          # print "Adding metadata file '$meta_path'<br />\n";
	          $metadata_files[$meta_path] = 1;
	        }

	      }
      }
    }
  }

  ksort($metadata_files);
  return $metadata_files;
}

# Takes a target epub file from the books directory and generates the
# location of where an HTML version should be put in the html output
# directory
function ebook_to_html_file ($target) {
  global $output_dir;

  $basename = basename($target);
  $out_file = preg_replace('/.epub$/i', '.html', $basename);
  $out_file = preg_replace('/[^a-z0-9 _\.-]/i', '', $out_file);

  $output_path = $output_dir . '/' . $out_file;
  
  return $output_path;
}

# Connects to the calibre library database, if already connected
# returns the existing connection.
function connect_to_db() {
  global $pdo;
  global $calibre_db;

  if (! is_null($pdo)) {
    return $pdo;
  }


  $dsn = "sqlite:$calibre_db";

  try {
    $pdo = new \PDO($dsn);
  } catch (\PDOException $e) {
    echo $e->getMessage();
  }

  return $pdo;
}

function fetch_custom_value($id, $table) {
  $pdo = connect_to_db();

  $table = preg_replace('/[^a-z0-9_-]/', '', $table);

  # print "fetch_custom_value('$id', '$table')<br />\n";

  $statement = $pdo->prepare("SELECT value FROM " . $table . " WHERE book = :id LIMIT 1;");
  $statement->bindValue(":id", $id);

  $custom_value = $statement->execute();

  while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
    if (isset($row["value"])) {
      ddmsg("fetch_custom_value($id, $table) = " . $row["value"]);
      return $row["value"];
    }
  }

  return NULL;
}


function get_metadata_db_tags_for_book($id) {
  $pdo = connect_to_db();

  $tags = array();

  $statement = $pdo->prepare('SELECT t.name FROM tags AS t JOIN books_tags_link AS btl ON btl.tag = t.id WHERE btl.book = :id;');
  $statement->bindValue(":id", $id);
  $book_data = $statement->execute();

  $path = NULL;
  while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
    if (isset($row["name"])) {
      array_push($tags, $row["name"]);
      ddmsg("Adding tag from main db '" . $row["name"] . "'");
    }
  }

  return $tags;
}


# Takes a book id number and fetches the books/ subdirectory associated.
function book_id_to_dir($id) {
  global $calibre_db;
  global $library_dir;

  $pdo = connect_to_db();

  $statement = $pdo->prepare('SELECT * FROM books WHERE id = :id;');
  $statement->bindValue(":id", $id);
  $book_data = $statement->execute();

  $path = NULL;
  while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
    if (isset($row["path"])) {
      $path = $library_dir . '/' . $row["path"];
      
      # Check for times we have to symlink to dodge badly named directories
      $symdata = bookdir_to_symlink_dir($path);
      if (is_array($symdata)) {
        $path = $symdata[1];
      }
      
      if (is_dir($path) || is_link($path)) {
        return $path;
      }
    }
  }

  return $path;
}

function book_id_to_db_meta($id) {
  global $calibre_db;

  $pdo = connect_to_db();

  $statement = $pdo->prepare('SELECT * FROM books WHERE id = :id LIMIT 1;');
  $statement->bindValue(":id", $id);
  $book_data = $statement->execute();

  $data = NULL;
  if ($book_data) {
    while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
      foreach ($row as $key => $value) {
	      if ($data == NULL)
	        $data = array();
        
	      $data[$key] = $value;
      }
    }
  }
  
  return $data;
}

function book_db_all_meta() {
  global $calibre_db;

  $pdo = connect_to_db();

  $statement = $pdo->prepare('SELECT * FROM books');
  $book_data = $statement->execute();

  $data = NULL;
  if ($book_data) {
    while ($row = $statement->fetch(\PDO::FETCH_ASSOC)) {
      if (isset($row["id"])) {
        $id = $row["id"];
        foreach ($row as $key => $value) {
	        if ($data == NULL)
	          $data = array();
          
	        $data[$id][$key] = $value;
        }
      }
    }
  }
  
  return $data;
}

# Looks in a target directory $dir to build a list of possible likely
# book files, then tries to return a epub if possible
function find_books_in_dir ($dir, $first = TRUE) {
  if (! is_dir($dir) && ! is_link($dir)) {
    print "Not a dir '$dir'<br />";
    return FALSE;
  }

  $choices = array();
  
  $dh = opendir($dir);
  while ($item = readdir($dh)) {
    # print "Considering $item<br />";
    if (! preg_match('/^\./', $item) 
        && preg_match('/\.(pdf|epub|mobi|azw3)$/i', $item, $matches))
    {
      $type = $matches[0];
      $path = $dir . '/' . $item;
      $choices[$type] = $path;

      # print "$path is a $type<br />";
    }
  }

  if ($first == FALSE) {
    return array_values($choices);
  }

  # $preferences = array( '.epub', '.mobi', '.azw3', '.pdf' );
  $preferences = array( '.epub' );
  foreach ($preferences as $pref) {
    if (isset($choices[$pref])) {
      return $choices[$pref];
    }
  }

  return NULL;
}

# Takes a target epub book file from books/ and invokes pandoc to
# convert it to an HTML file.  If there is already an HTML file
# returns that, if the book file is newer than the HTML file it will
# delete the HTML file and regenerate it.
function generate_book($target) {
  global $pandoc_bin;
  global $output_dir;
  
  if (! file_exists($target)) {
    print "File '$target' doesn't exist, can't generate HTML version<br />\n";
    return FALSE;
  }

  if (! file_exists($pandoc_bin)) {
    print "Pandoc binary '$pandoc_bin' doesn't exist, can't convert '$target'<br />\n";
    return FALSE;
  }

  if (! is_dir($output_dir)) {
    print "Cannot locate output directory '$output_dir', can't convert '$target'<br />\n";
    return FALSE;
  }

  if (! is_writeable($output_dir)) {
    print "Cannot write to '$output_dir' so can't convert '$target'<br />\n";
    return FALSE;
  }

  $output_path = ebook_to_html_file($target);

  if (file_exists($output_path) 
      && filemtime($target) > filemtime($output_path)) 
  {
    print "Converted book exists, but source is newer, attempting to delete old copy to refresh<br />";
    unlink($output_path);
  }
  /* else {
     print "file exists? " . file_exists($output_path) . "<br />";
     print "target mtime<br />";
     print filemtime($target) . "<br />";
     print "output mtime<br />";
     print filemtime($output_path) . "<br />";
     }
   */

  if (! file_exists($output_path)) {
    $cmd = "$pandoc_bin -f epub -t html -o '$output_path' '$target' --standalone --self-contained --table-of-contents";
    print "$cmd<br />\n";

    exec($cmd, $out, $ret);
    if ($ret == 0) {
      print "Successfully converted '$target' to '$output_path'<br />\n";
    }
    else {
      print "Conversion attempt returned '$ret' said: <br />\n";
      print "<pre>";
      print_r($out);
      print "</pre>\n";
    }
  }

  return $output_path;
}

# Its not for security its for letting dots exist in regexps.
function escape_str($str) {
  return preg_replace('/\./', '\.', $str);
}




# Get criteria, what are we doing?
$search = "";
$title_suffix = "";
$search_string = "";
if (isset($_GET["search"])) {
  if ($_GET["search"] == 'NO_REALLY_ALL_BOOKS') {
    $search = '.*';
    $title_suffix = "All Books";
    $search_string = 'NO_REALLY_ALL_BOOKS';
  }
  else {
    $search = preg_replace('/[^a-z0-9 _\(\)-\.]/i', "", $_GET["search"]);
    $title_suffix = "Search $search";
    $search_string = $search;
  }
}

$order = NULL;
if (isset($_GET["order"])) {
  $order = preg_replace('/[^a-z0-9_]/i', '', $_GET["order"]);
}

$tag_dump = false;
if (isset($_GET["tag_dump"])) {
  $tag_dump = true;
  $title_suffix = "Showing all tags";
}

$author_dump = false;
if (isset($_GET["author_dump"])) {
  $author_dump = true;
  $title_suffix = "Showing all authors";
}

$convert_book = "";
if (isset($_GET["convert_book"])) {
  $convert_book = preg_replace('/[^\d]/i', "", $_GET["convert_book"]);
  $title_suffix = "Converting book ID $convert_book";
}





# Start the output now we know what we're doing.
print "<html><head><title>Shoddy Bookshelf $title_suffix</title></head><body>";



# Convert the book identified by the id number $id, this exec calls to
# pandoc and there is a very good chance there is a security risk here.
if (strlen($convert_book) > 0) {
  $id = $convert_book;
  $book_dir = book_id_to_dir($id);
  # print "Bookdir: '$book_dir'<br />";
  $book_source = find_books_in_dir($book_dir, TRUE);
  # print "book_source: '$book_source'<br />";
  $bookfile = generate_book($book_source);
  if (file_exists($bookfile)) {
    print "<br /><br />\nRead: <a href=\"$bookfile\">$bookfile</a><br /><br />\n";
  }
}

# Output all the tags as clickable links
elseif ($tag_dump) {
  print "Listing all tags<br /><hr /><br />\n";

  if (! file_exists($library_dir) || ! is_dir($library_dir)) {
    print "Book Library dir '$library_dir' doesn't exist, nothing to search<br />\n";
    print "<a href=\"" . $_SERVER["PHP_SELF"] . "\">Return to index</a><br />\n";
    die("done");
  }

  $metadata_files = generate_metadata_file_list($library_dir);

  # Loop the metadata files with found
  $tags = array();
  foreach (array_keys($metadata_files) as $file) {
    if (file_exists($file)) {
      $xml = simplexml_load_file($file);
    }
    else {
      print "Error file '$file' doesn't exist<br />\n";
      continue;
    }

    if (is_object($xml->metadata->children('dc', true)->subject)) {
	    foreach(get_object_vars($xml->metadata->children('dc', true)->subject) as $tag) {

        # Avoid leaking ignored tags in the list all tags view
        $skip = false;
        foreach($ignore_tags as $index => $it) {
          if (preg_match($it, $tag))
          {
            $skip = true;
          }
        }
        if ($skip)
        {
          continue;
        }
        
        
	      if (isset($tags[$tag])) {
	        $tags[$tag] += 1;
	      }
	      else {
	        $tags[$tag] = 1;
	      }
	    }
    }

  }

  ksort($tags, SORT_FLAG_CASE|SORT_NATURAL);

  foreach ($tags as $tag => $count) {
    print "Tag: <a href=\"" . $_SERVER["PHP_SELF"] . "?search=$tag\">$tag (count $count)</a><br />\n";
  }

  print "<br /><br /><hr /><br /><br />\n";
}


# Output all the authors as clickable links
elseif ($author_dump) {
  print "Listing all authors<br /><hr /><br />\n";

  if (! file_exists($library_dir) || ! is_dir($library_dir)) {
    print "Book Library dir '$library_dir' doesn't exist, nothing to search<br />\n";
    print "<a href=\"" . $_SERVER["PHP_SELF"] . "\">Return to index</a><br />\n";
    die("done");
  }

  $metadata_files = generate_metadata_file_list($library_dir);

  # Loop the metadata files with found
  $authors = array();
  
  foreach (array_keys($metadata_files) as $file) {
    if (file_exists($file)) {
      $xml = simplexml_load_file($file);
    }
    else {
      print "Error file '$file' doesn't exist<br />\n";
      continue;
    }

    if (isset($xml->metadata->children('dc', true)->creator)) {
	    foreach(get_object_vars($xml->metadata->children('dc', true)->creator) as $author) {
        # print "Setting for $author<br />";
	      if (isset($authors[$author])) {
	        $authors[$author] += 1;
	      }
	      else {
	        $authors[$author] = 1;
	      }
      }
	  }
  }

  ksort($authors, SORT_FLAG_CASE|SORT_NATURAL);

  foreach ($authors as $author => $count) {
    print "Author: <a href=\"" . $_SERVER["PHP_SELF"] . "?search=".escape_str($author)."\">$author (count $count)</a><br />\n";
  }
  
  print "<br /><br /><hr /><br /><br />\n";
}





# The default search action.  It doesn't cache anything and just reads
# the filesystem and metadata.opf files every time to search.  This is
# likely inefficient but also it does work well enough for a small and
# light amount of use.
elseif (strlen($search) > 0) {

  # If we're using output templates quickly clear old links, so anything broken or > 24h old
  if (isset($output_templates) && isset($output_template_dir) && is_dir($output_template_dir))
  {
    $oldest_symlink = time() - (60 * 60 * 24);
    $contents = scandir($output_template_dir);
    foreach($contents as $item)
    {
      $path = "$output_template_dir/$item";

      # Skip non-symlinks
      if (! is_link($path)) {
        continue;
      }

      # symlink broken
      if (linkinfo($path) < 0) {
        unlink($path);
      }

      $stat = lstat($path);
      # print_r($stat);

      if ($stat["ctime"] <= $oldest_symlink) {
        # print "link is too old, removing (" . $stat["ctime"] . " <= $oldest_symlink)<br />";
        unlink($path);
      }

      # print "$path<br />";
    }
  }

  
  echo "Searching books for '$search'<br /><br />Order by: \n";
  
  echo "<a href=\"" . generate_self_link_url($url_args, [ "search=$search_string", 'order=db_date' ]) . '">DB modification date (newest first)</a>';
  echo "\n|\n";
  
  echo "<a href=\"" . generate_self_link_url($url_args, [ "search=$search_string", 'order=file_mtime' ]) . '">File modification date (newest first)</a>';
  echo "\n|\n";

  echo "<a href=\"" . generate_self_link_url($url_args, [ "search=$search_string", 'order=pub_date' ]) . '">Publication date (newest first)</a>';
  echo "\n|\n";

  echo "<a href=\"" . generate_self_link_url($url_args, [ "search=$search_string", 'order=title' ]) . '">Book Title</a>';
  echo "\n|\n";

  echo "<a href=\"" . generate_self_link_url($url_args, [ "search=$search_string", 'order=author' ]) . '">Author</a>';

  echo "<br />\n";
  
  print generate_search_form_buttons($search) . "<br />";

  print "<br /><hr /><br /><br />\n";



  if (! file_exists($library_dir) || ! is_dir($library_dir)) {
    print "Book Library dir '$library_dir' doesn't exist, nothing to search<br />\n";
    print "<a href=\"" . $_SERVER["PHP_SELF"] . "\">Return to index</a><br />\n";
    die("done");
  }

  $metadata_files = generate_metadata_file_list($library_dir);

  # Get all the DB metadata for everything because why not
  $db_meta = book_db_all_meta();

  # Stores data structures of found books for later outputting
  $found_book_data = array();
  
  # Prepare our search pattern
  $cooked_search = preg_replace('/\(/', '\(', $search);
  $cooked_search = preg_replace('/\)/', '\)', $cooked_search);
  
  $search_pattern = '/' . $cooked_search . '/i';
  # print "<pre>search pattern: $search_pattern</pre><br />";
  
  # Loop the metadata files we found
  foreach (array_keys($metadata_files) as $file) {

    # Load the file or bail.
    if (file_exists($file)) {
      $xml = simplexml_load_file($file);
      # print "Searching '$file'<br />\n";
      ddmsg($file);
    }
    else {
      print "Error file '$file' doesn't exist<br />\n";
      continue;
    }
    
    if (! isset($xml->metadata)) {
      print "Error reading metadata from '$file', skipping<br />\n";
      continue;
    }

    # $found = Did we find a book we want to show
    # $ignore = Do we want to hide it and not show it
    $found = FALSE;
    $ignore = FALSE;


    $id = NULL;
    if (is_object($xml->metadata->children('dc', true)->identifier)) {
      $obj = (string) $xml->metadata->children('dc', true)->identifier;
      if (gettype($obj) == "string" && preg_match('/^\d+$/', $obj)) {
        $id = $obj;
      }
    }

    # Build an array of authors as we go
    $creators = array();
    foreach ($xml->metadata->children('dc', true) as $key => $item) {
      # print "XML '$key' => item '$item'<br />";
      if (! $ignore) {

        if ($key == "creator" && isset($item)) {
          # print "Attempting to set '$item' to '$key'<br />";
          $creators[strval($item)] = $key;
        }

        if (preg_match($search_pattern, $item)) {
          # print "YES '$item' matched '$search_pattern'<br />";
          $found = TRUE;
        }
        
        foreach($ignore_filters as $index => $ig) {
          if (preg_match($ig, $item)) {
	          # print "IGNORING '$item' from '$ig'<br />";
	          $ignore = TRUE;
	        }
        }
      }
    }

    
    # Create and also search the tags array, this processes ignores locally
    $tags = array();
    $potential_tags = array();

    # Get tags from local metadata file
    if (is_object($xml->metadata->children('dc', true)->subject)) {
	    foreach(get_object_vars($xml->metadata->children('dc', true)->subject) as $tag)
      {
        array_push($potential_tags, $tag);
      }
    }

    # lookup tags from the main DB, sometimes apparently these two don't sync
    if (isset($id)) {
      $main_db_tags = get_metadata_db_tags_for_book($id);
      foreach($main_db_tags as $mdbt) {
        if (! in_array($mdbt, $potential_tags, true)) {
          array_push($potential_tags, $mdbt);
        }
      }
    }

    # And loop over our whole tag list checking it for ignores
    foreach($potential_tags as $tag) {
	    # array_push($tags, $tag);

      # Look for ignorable things
      foreach($ignore_tags as $index => $it) {
        if (preg_match($it, $tag))
        {
          $ignore = TRUE;
        }
      }

      if (! $ignore) {
        ddmsg("xml->metadata search found tag '$tag'");
        # Check for match
	      if (preg_match($search_pattern, $tag)) {
          $found = TRUE;
        }

        # Build array
	      if (isset($tags[$tag])) {
	        $tags[$tag] += 1;
	      }
	      else {
	        $tags[$tag] = 1;
	      }
	    }
    }


    # Override the ignore system if we have the keys
    if (isset($ignore) && isset($ignore_all_filters) && $ignore_all_filters == true)
    {
      $ignore = FALSE;
    }
    
    # If found and we aren't ignoring then output    
    if ($found && ! $ignore && isset($id)) {
      $found_book_data[$id]["id"] = $id;
      $found_book_data[$id]["file"] = $file;
      $found_book_data[$id]["tags"] = $tags;
      $found_book_data[$id]["creators"] = $creators;
      $found_book_data[$id]["xml"] = $xml;
      $found_book_data[$id]["meta"] = $db_meta[$id];
    }

  }

  
  # Having gathered up all our metadata sort the results we found.

  # Sort the results
  if (isset($order) && $order == "db_date") {
    # reverse date sorter, so if A > B is -1, if A < B is 1 if you
    # want to sort with later dates later in the array reverse this
    # logic.
    $sorter = function($a, $b) {
      $ad = strtotime($a["meta"]["last_modified"]);
      $bd = strtotime($b["meta"]["last_modified"]);

      if ($ad == $bd) {
        return 0;
      }
      elseif ($ad > $bd) {
        return -1;
      }
      elseif ($ad < $bd) {
        return 1;
      }
    };


    usort($found_book_data, $sorter);
  }

  elseif (isset($order) && $order == "pub_date") {
    # reverse date sorter, so if A > B is -1, if A < B is 1 if you
    # want to sort with later dates later in the array reverse this
    # logic.
    $sorter = function($a, $b) {
      $ad = strtotime($a["meta"]["pubdate"]);
      $bd = strtotime($b["meta"]["pubdate"]);

      if ($ad == $bd) {
        return 0;
      }
      elseif ($ad > $bd) {
        return -1;
      }
      elseif ($ad < $bd) {
        return 1;
      }
    };

    usort($found_book_data, $sorter);
  }

  elseif (isset($order) && $order == "title") {
    $sorter = function($a, $b) {
      $a_xml = $a["xml"];
      $ad = $a_xml->metadata->children('dc', true)->title;

      $b_xml = $b["xml"];
      $bd = $b_xml->metadata->children('dc', true)->title;

      return strcmp($ad, $bd);
    };

    usort($found_book_data, $sorter);
  }

  elseif (isset($order) && $order == "author") {
    $sorter = function($a, $b) {
      $ad = $a["meta"]["author_sort"];
      $bd = $b["meta"]["author_sort"];
      return strcmp($ad, $bd);
    };

    usort($found_book_data, $sorter);
  }

  elseif (isset($order) && $order == "file_mtime") {
    foreach ($found_book_data as $fbd) {
      $id = $fbd["id"];

      # If we have both continue
      if (isset($found_book_data[$id]["bookfile"])
        and isset($found_book_data[$id]["bookfile_mtime"]))
      {
        continue;
      }

      # If we're missing the bookfile then fill it in and also fill
      # in the mtime
      if (! isset($found_book_data[$id]["bookfile"])
        and isset($found_book_data[$id]["file"]))
      {
        $bookfile = get_epub_from_metadata($found_book_data[$id]["file"]);
        if (isset($bookfile) && file_exists($bookfile))
        {
          $found_book_data[$id]["bookfile"] = $bookfile;
          $found_book_data[$id]["bookfile_mtime"] = filemtime($bookfile);

          # echo "$id: '$bookfile' '". $found_book_data[$id]["bookfile_mtime"] . "'<br />\n";
        }
      }
    }
    
    $sorter = function($a, $b) {
      if (isset($a["bookfile_mtime"]))
        $ad = $a["bookfile_mtime"];
      else {
        # echo "no bookfile_mtime for id:" . $a["id"] . " file:" . $a["file"] . "<br />\n";
        $ad = 0;
      }

      if (isset($b["bookfile_mtime"]))
        $bd = $b["bookfile_mtime"];
      else {
        # echo "no bookfile_mtime for id:" . $b["id"] . " file:" . $b["file"] . "<br />\n";
        $bd = 0;
      }

      
      return $bd <=> $ad;
    };

    usort($found_book_data, $sorter);
  }
  
  else {
    # Just output by ID and do nothing to sort
  }

  # Output the results
  foreach ($found_book_data as $fb) {

    $id = $fb["id"];
    $file = $fb["file"];
    $tags = $fb["tags"];
    $creators = $fb["creators"];
    $xml = $fb["xml"];
    $xml_meta = $xml->metadata->meta;
    $meta = $fb["meta"];

    ddmsg($fb);

    # print(print_r($fb));
    
    print "<table><tr>";
    
    $cover_file = get_cover_from_metadata($file);
    # if (isset($cover_file) && file_exists($cover_file) && ! preg_match('/#/', $cover_file)) {
    if (isset($cover_file) && file_exists($cover_file)) {
      $ent = htmlentities($cover_file);
      print "<td style=\"vertical-align: top;\"><img src=\"$ent\" width=\"100px\" height=\"150px\" /></td>";
    }
    
    # Output results
    print "<td style=\"vertical-align: top;\">";
    ksort($creators, SORT_FLAG_CASE|SORT_NATURAL);
    $creator_links = array();
    foreach($creators as $author => $mdt) {
      $link = "<a href=\""
            . $_SERVER["PHP_SELF"]
            . "?search="
            . # escape_str($xml->metadata->children('dc', true)->creator)
              escape_str($author)
            . "\">"
            . $author
            . "</a>";
      array_push($creator_links, $link);
    }
    if (count($creator_links) == 1) {
      print "Author: " . $creator_links[0] . "<br />\n";
    }
    else {
      print "Authors: " . implode(", ", $creator_links) . "<br />\n";
    }
    
    print "Title: " . $xml->metadata->children('dc', true)->title . "<br />\n";
    if (isset($meta["pubdate"])) {
      print "Publication Date: " . $meta["pubdate"] . "<br />";
    }
    else {
      print "Publication Date: " . $xml->metadata->children('dc', true)->date . "<br />\n";
    }


    # Series name is in the XML file for the book
    # https://www.php.net/manual/en/simplexmlelement.attributes.php#97266
    $calibre_series = NULL;
    if ($xml_meta["name"] == "calibre:series") {
      $calibre_series = $xml_meta["content"];
    }

    if (isset($calibre_series)) {
      print "Series Name: " . $calibre_series . "<br />";
      $fb["calibre_series"] = strval($calibre_series);

      # Series index is in the meta
      if (isset($meta["series_index"]))
        print "Series Index: " . $meta["series_index"] . "<br />";

    }
    
    if (isset($meta["last_modified"]))
      print "DB Modification Time: " . $meta["last_modified"] . "<br />";


    # Any custom fields get inserted here
    foreach($custom_fields as $table => $label) {
      # print "Thinking about fetching '$table' for '$id'<br />\n";
      if (isset($id) and isset($table) and isset($label)) {
        $value = fetch_custom_value($id, $table);

        if (isset($value)) {

          # Transform the value somehow
          if (isset($custom_fields_output)
              && array_key_exists($table, $custom_fields_output))
          {
            $cfo_filter = $custom_fields_output[$table];

            switch($cfo_filter)
            {
              case "boolean":
              if ($value)
                $value = "true";
              break;

              case "yesno":
              if ($value)
                $value = "yes";
              break;
            }
          }

          # And output what we got
          print "$label: $value<br />\n";
        }
      }
    }


    # Insert the description at the end.
    if ($xml->metadata->children('dc', true)->description) {
      print "Description: " . strip_tags($xml->metadata->children('dc', true)->description, '<br><a><p>') . "<br />\n";
      # print "Description: " . $xml->metadata->children('dc', true)->description . "<br />\n";
    }
    
    $tag_links = array();
    foreach ($tags as $key => $value) {
      array_push($tag_links, "<a href=\"" . $_SERVER["PHP_SELF"] . "?search=$key\">$key</a>");
    }
    
    print "Tags: " . join(", ", $tag_links) . "<br />\n";
    
    
    
    # Show book files for download
    $all_books = find_books_in_dir(book_id_to_dir($id), FALSE);
    if (is_array($all_books)) {
      foreach ($all_books as $book) {
        $ext = pathinfo($book, PATHINFO_EXTENSION);

        # 2026-11-21 we're recreating export filenames, so symlink files into place if there's a template
        if (isset($output_templates) && is_array($output_templates) && isset($output_templates[$ext])
            && isset($output_template_dir) && is_dir($output_template_dir))
        {
          # Get the value as a template
          $out_template = $output_templates[$ext];
          # $out_name = $out_template;

          $chunk_limits = array();
          $out_components = array();
          foreach(preg_split('/\s+/', $out_template) as $chunk) {
            $element = $chunk;
            if (preg_match('/{(.+):\.(\d+)}$/', $chunk, $matches)) {
              $chunk_limits[$matches[1]] = $matches[2];
              ddmsg("Limiting '$matches[1]' to '$matches[2]'");
              $element = "{" . $matches[1] . "}";
            }
            array_push($out_components, $element);
          }
          $out_name = implode(" ", $out_components);
          ddmsg("out_name: '" . $out_name . "'");

          $replacements = array(
            "title" => $meta["sort"],
            "authors" => implode(", ", array_keys($creators))
          );

          if (isset($fb["calibre_series"])) {
            $replacements["series"] = $fb["calibre_series"];
          }
          if (isset($meta["series_index"])) {
            $replacements["series_index"] = $meta["series_index"];
          }
          
          # print "out_template: '$out_template'<br />";
          # print(print_r($replacements));
          # print "<br />";

          foreach($replacements as $key => $value) {
            if (isset($chunk_limits[$key])) {
              ddmsg("limiting '$key' to $chunk_limits[$key] characters");
              $value = substr($value, 0, $chunk_limits[$key]);
            }
            ddmsg("Replacement: '" . $key . "' value: '" . $value . "'");
            $out_name = str_replace("{" . $key . "}", $value, $out_name);
          }
          
          # Remove path seperators
          $out_name = str_replace('/', '_', $out_name);
          
          
          $out_name = $out_name . "." . $ext;
          $out_path = "$output_template_dir/$out_name";
          $symlink_file_path  = "../$book";
          # print "$out_path<br />";
          # print "$symlink_file_path<br />";

          # Already exists, offer download
          if (is_link($out_path)) {
            # print "link exists '$out_path'<br />";
            # print "goes to: " . readlink($out_path) . "<br />";
            
            # Exists but wrong location?  Remove and recreate
            if (readlink($out_path) != $symlink_file_path) {
              # print "but its the wrong location: '" . readlink($out_path) . "' so recreating<br />";
              unlink($out_path);
              symlink($symlink_file_path, $out_path);
            }
            print "Download <a href=\"$out_path\">$ext</a><br />\n";
          }
          
          # Doesn't exist?  Create
          else {
            # print "fresh symlink creation: $out_path<br />";
            if (! symlink($symlink_file_path, $out_path)) {
              print "Error generating symlink('$symlink_file_path', '$out_path')";
            }
            print "Download <a href=\"$out_path\">$ext</a><br />\n";
          }
        }

        # No template?  just offer usefulness
        else {
          print "Download <a href=\"$book\">$ext</a><br />\n";
        }
      }
    }
    
    # Check for an epub for offering reading online
    if (isset($fb["bookfile"])) {
      $bookfile = $fb["bookfile"];
    }
    else {
      $bookfile = get_epub_from_metadata($file);
    }
    
    if (isset($bookfile) && file_exists($bookfile)) {
      $output_path = ebook_to_html_file($bookfile);
	    if (file_exists($output_path)) {
        
	      # Check for newness
        if (isset($fb["bookfile_mtime"])) {
          $original_mtime = $fb["bookfile_mtime"];
        }
        else {
	        $original_mtime = filemtime($bookfile);
        }

	      $online_mtime = filemtime($output_path);
        
	      if ($original_mtime > $online_mtime) {
	        print "<br />Book file has been updated, click to refresh it, or keep reading the old copy.<br />";
	        print "<br /><a href=\"" . $_SERVER["PHP_SELF"] . "?convert_book=$id\">Refresh book for online reading</a><br />";
	      }
        
        # print "bookfile: '$bookfile'<br />";
        # print "output_path '$output_path'<br />\n";
        print "<br /><a href=\"$output_path\">Read: $output_path</a><br />\n";
      }
      else {
        print "<br /><a href=\"" . $_SERVER["PHP_SELF"] . "?convert_book=$id\">Convert book for online reading</a><br />";
      }
    }
    else {
      $pdf_file = get_bookfile_from_metadata($file, 'pdf');
      if (isset($pdf_file) && file_exists($pdf_file)) {
        print "<br /><a href=\"$pdf_file\">Read PDF Version '$pdf_file' online</a><br />\n";
      }
    }
    
    print "</td></tr></table>\n";
    
    # End of found entry
    print "<br /><hr /><br />";
    
  }

  /* else {
   *   print "<pre>";
   *   print "NOT FOUND<br />";
   *   print_r($xml);
   *   print_r($tags);
   *   print "</pre>";
   * }
   */

  print "<br /><br /><hr /></br /><br />\n";

}

else {
  $search = "";
}


print generate_search_form_buttons($search) . "<br />";
print "<a href=\"" . $_SERVER["PHP_SELF"] . "\">Return to index</a><br />\n";


print "</body></html>\n";

?>
